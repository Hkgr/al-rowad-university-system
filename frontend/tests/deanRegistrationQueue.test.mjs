import assert from 'node:assert/strict'
import test from 'node:test'
import {
  decisionDeadline,
  matchesStudent,
  requestHours,
  sharedTerm,
} from '../src/features/dean-dashboard/utils/registrationQueue.js'

test('hours collapse into one figure and flag a projection over the maximum', () => {
  assert.deepEqual(
    requestHours('initial', { hours: { request_hours: 15, projected_hours: 15, max_allowed_hours: 18 } }),
    { main: 15, unit: 'ساعة', projected: 15, max: 18, over: false, ratio: 15 / 18 },
  )
  const approved = requestHours('initial', { hours: { request_hours: 9, approved_snapshot: { request_hours_at_approval: 18, projected_hours_at_approval: 21, max_allowed_hours_at_approval: 18 } } })
  assert.equal(approved.main, 18)
  assert.equal(approved.over, true)
  assert.equal(approved.ratio, 1)
  assert.equal(requestHours('modification', { hours: { change_hours: -3 } }).main, -3)
  assert.equal(requestHours('replacement', { items: [{}, {}] }).main, 2)
  assert.equal(requestHours('initial', {}).ratio, null)
})

test('decision deadline is urgent only inside its last open day', () => {
  const now = '2026-12-01T10:00:00Z'
  const row = (endsAt, open = true) => ({ registration_calendar: { advisor_approval_ends_at: endsAt, advisor_decision_open: open } })
  assert.deepEqual(decisionDeadline(row('2026-12-01T20:00:00Z'), now), { endsAt: '2026-12-01T20:00:00Z', open: true, urgent: true, hoursLeft: 10 })
  assert.equal(decisionDeadline(row('2026-12-05T10:00:00Z'), now).urgent, false)
  assert.equal(decisionDeadline(row('2026-11-30T10:00:00Z'), now).open, false)
  assert.equal(decisionDeadline(row('2026-12-01T20:00:00Z', false), now).urgent, false)
  assert.equal(decisionDeadline({}, now).endsAt, null)
})

test('a term shared by every row is shown once; mixed terms stay per row', () => {
  const term = (semester, deadline) => ({
    academic_year: { year_name: '2026-2027' },
    semester: { semester_name: semester },
    registration_calendar: { phase: 'advisor_review', advisor_approval_ends_at: deadline },
  })
  assert.equal(sharedTerm([term('الأول', 'x'), term('الأول', 'x')]).semesterName, 'الأول')
  assert.equal(sharedTerm([term('الأول', 'x'), term('الثاني', 'x')]), null)
  assert.equal(sharedTerm([]), null)
})

test('search matches student number, name or program', () => {
  const row = { student: { student_number: '2024001', full_name: 'ليلى الحسن', program: { program_name: 'هندسة البرمجيات' } } }
  assert.ok(matchesStudent(row, '2024'))
  assert.ok(matchesStudent(row, 'ليلى'))
  assert.ok(matchesStudent(row, 'البرمجيات'))
  assert.ok(matchesStudent(row, '  '))
  assert.ok(!matchesStudent(row, 'سامر'))
})
