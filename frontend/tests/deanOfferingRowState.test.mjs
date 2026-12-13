import assert from 'node:assert/strict'
import test from 'node:test'
import {
  buildSendPlan,
  groupCounts,
  offeringRowState,
  progressSteps,
  registrationWindowFor,
  registrationWindowLabel,
  suggestedSemesterId,
} from '../src/features/dean-dashboard/utils/deanOfferingRowState.js'

const coverage = (overrides = {}) => ({
  components_defined: true,
  complete: false,
  required_roles: ['theoretical'],
  missing_roles: ['theoretical'],
  ...overrides,
})
const row = (courseType, offering, id = 1) => ({ program_course_id: id, course_type: courseType, course: { course_code: `C${id}` }, offering })
const closed = (overrides = {}) => ({
  course_offering_id: 10,
  status: 'closed',
  instructor_coverage: coverage(),
  pending_assignment_roles: [],
  semester_offering_governance: { status: 'draft', is_selected: true, materialized_at: null },
  ...overrides,
})
const staffed = overrides => closed({ instructor_coverage: coverage({ complete: true, missing_roles: [] }), ...overrides })

test('each row has exactly one status and one next action', () => {
  assert.deepEqual(
    (({ key, group, action }) => ({ key, group, action }))(offeringRowState(row('mandatory', null), 'first')),
    { key: 'unsaved', group: 'prepare', action: null },
  )
  assert.equal(offeringRowState(row('mandatory', closed({ status: 'open' })), 'first').action, 'view')

  const elective = offeringRowState(row('elective', closed()), 'first')
  assert.equal(elective.group, 'teachers')
  assert.equal(elective.action, 'assign')
  assert.match(elective.hint, /لن تُرسل/)

  const mandatory = offeringRowState(row('mandatory', closed()), 'first')
  assert.equal(mandatory.key, 'needs-teacher-exception')
  assert.match(mandatory.hint, /فتح استثنائي/)

  const pending = offeringRowState(row('mandatory', closed({ pending_assignment_roles: ['theoretical'] })), 'first')
  assert.equal(pending.group, 'ready')
  assert.equal(pending.action, 'submit')
  assert.match(pending.label, /بانتظار النائب/)

  assert.equal(offeringRowState(row('mandatory', staffed()), 'first').label, 'جاهزة للإرسال')
})

test('returned, submitted, exceptional and undefined-component rows say why', () => {
  const returned = offeringRowState(row('mandatory', staffed({ semester_offering_governance: { status: 'returned', return_note: 'السعة كبيرة' } })), 'first')
  assert.equal(returned.action, 'resubmit')
  assert.match(returned.hint, /السعة كبيرة/)

  const submitted = offeringRowState(row('mandatory', closed({ pending_assignment_roles: ['theoretical'], semester_offering_governance: { status: 'submitted' } })), 'first')
  assert.equal(submitted.group, 'review')
  assert.match(submitted.hint, /المدرس أولًا ثم الطرح/)

  const exception = offeringRowState(row('mandatory', closed({ exceptional_opening_request: { status: 'submitted' } })), 'first')
  assert.equal(exception.key, 'exception-review')
  assert.match(exception.hint, /النائب العلمي/)
  assert.doesNotMatch(`${exception.label} ${exception.hint}`, /الإداري|النائبين/, 'exceptional opening needs the scientific VP only')

  const undefinedComponents = offeringRowState(row('mandatory', closed({ instructor_coverage: { components_defined: false } })), 'first')
  assert.equal(undefinedComponents.action, null)
  assert.match(undefinedComponents.hint, /الكتالوج/)
})

test('electives and summer courses ask for the minimum the server requires', () => {
  assert.equal(offeringRowState(row('elective', staffed()), 'first').needsMinimum, true)
  assert.equal(offeringRowState(row('mandatory', staffed()), 'first').needsMinimum, false)
  assert.equal(offeringRowState(row('mandatory', staffed()), 'summer').needsMinimum, true)
  assert.match(offeringRowState(row('elective', staffed()), 'first').hint, /الحد الأدنى/)
  assert.equal(offeringRowState(row('elective', staffed()), 'first', '15').hint, null)
  assert.equal(offeringRowState(row('elective', staffed({ status: 'open' })), 'first').needsMinimum, false)
})

test('the send plan matches what the server will accept, before anything is sent', () => {
  const rows = [
    row('mandatory', staffed(), 1),
    row('mandatory', closed(), 2),
    row('elective', closed(), 3),
    row('elective', staffed(), 4),
    row('elective', staffed(), 5),
    row('mandatory', closed({ exceptional_opening_request: { status: 'submitted' } }), 6),
    row('mandatory', staffed({ status: 'open' }), 7),
    row('mandatory', staffed({ semester_offering_governance: { status: 'submitted' } }), 8),
  ]
  const plan = buildSendPlan(rows, 'first', { 5: '12' })
  assert.deepEqual(plan.submit.map(item => item.program_course_id), [1, 5])
  assert.deepEqual(plan.exception.map(item => item.program_course_id), [2])
  assert.deepEqual(plan.skipped.map(item => [item.row.program_course_id, item.reason]), [
    [3, 'اختيارية بلا مدرس'],
    [4, 'ينقصها الحد الأدنى للتسجيل'],
    [6, 'طلب الفتح الاستثنائي مرسل سابقًا'],
  ])
})

test('progress points at the first unfinished step and counts groups', () => {
  const rows = [row('mandatory', staffed({ status: 'open' }), 1), row('mandatory', closed(), 2), row('elective', null, 3)]
  const { steps, current } = progressSteps(rows, 'first', { state: 'none' })
  assert.equal(current, 'prepare')
  assert.equal(steps[0].value, '2/3 محفوظة')
  assert.equal(steps[4].value, 'لم يُنشر موعد')
  assert.deepEqual(groupCounts(rows, 'first'), { all: 3, prepare: 1, teachers: 1, ready: 0, returned: 0, review: 0, open: 1 })
  assert.equal(progressSteps([], 'first').current, 'prepare')
})

test('registration window and suggested semester come from the published calendar', () => {
  const event = (code, semesterId, startsAt, endsAt, extra = {}) => ({
    event_type: { event_type_code: code },
    semester: semesterId ? { semester_id: semesterId } : null,
    starts_at: startsAt,
    ends_at: endsAt,
    cancelled: false,
    ...extra,
  })
  const events = [
    event('course_registration', 1, '2026-09-01T00:00:00Z', '2026-09-10T00:00:00Z'),
    event('course_registration', 2, '2027-02-01T00:00:00Z', '2027-02-10T00:00:00Z'),
    event('study_period', 2, '2027-02-11T00:00:00Z', '2027-06-01T00:00:00Z'),
    event('course_registration', 2, '2027-01-01T00:00:00Z', '2027-01-05T00:00:00Z', { cancelled: true }),
  ]
  assert.deepEqual(registrationWindowFor(events, 1, '2026-09-05T00:00:00Z').state, 'open')
  assert.equal(registrationWindowFor(events, 1, '2026-12-01T00:00:00Z').state, 'ended')
  assert.equal(registrationWindowFor(events, 2, '2026-12-01T00:00:00Z').state, 'upcoming')
  assert.equal(registrationWindowFor(events, 3, '2026-12-01T00:00:00Z').state, 'none')
  assert.equal(registrationWindowLabel(registrationWindowFor(events, 2, '2026-12-01T00:00:00Z')), 'يبدأ 2027-02-01')

  assert.equal(suggestedSemesterId(events, '2026-09-05T00:00:00Z'), '1')
  assert.equal(suggestedSemesterId(events, '2026-12-01T00:00:00Z'), '2')
  assert.equal(suggestedSemesterId(events, '2027-03-01T00:00:00Z'), '2')
  assert.equal(suggestedSemesterId([], '2027-03-01T00:00:00Z'), null)
})
