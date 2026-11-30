// One status and one next action per semester-offering row, so the dean sees
// what to do now instead of combining offering, coverage and governance states.
// Presentation only: every rule here mirrors a check the server enforces.
import {
  instructorAssignmentsPendingApproval,
  instructorCoverageReadyToSend,
  instructorCoverageSummary,
} from './courseOfferingDisplay.js'
import { universityDateKey } from '../../academic-calendar/calendarUtils.js'
import {
  governanceProposalEditable,
  isRegularMandatoryCourse,
  requiresSemesterOfferingMinimum,
} from './deanOfferingPlanner.js'

export const ROW_GROUPS = Object.freeze([
  { key: 'all', label: 'الكل' },
  { key: 'prepare', label: 'لم تُحفظ' },
  { key: 'teachers', label: 'ينقصها مدرس' },
  { key: 'ready', label: 'جاهزة للإرسال' },
  { key: 'returned', label: 'معادة للتعديل' },
  { key: 'review', label: 'عند النواب' },
  { key: 'open', label: 'مفتوحة' },
])

export const ROW_TONES = Object.freeze({
  amber: 'bg-amber-500/10 text-amber-800 border-amber-500/20',
  red: 'bg-red-500/10 text-red-700 border-red-500/20',
  sky: 'bg-sky-500/10 text-sky-800 border-sky-500/20',
  green: 'bg-green-500/10 text-green-700 border-green-500/20',
  slate: 'bg-slate-500/10 text-slate-600 border-slate-500/25',
})

function currentException(offering) {
  const request = offering?.exceptional_opening_request
  return request && request.status !== 'superseded' ? request : null
}

function minimumMissing(row, semesterCode, minimum) {
  if (!requiresSemesterOfferingMinimum(row, semesterCode)) return false
  return !(Number(minimum) >= 1)
}

/**
 * @returns {{ key: string, group: string, tone: string, label: string, hint: string|null,
 *   action: 'assign'|'submit'|'resubmit'|'view'|null, needsMinimum: boolean }}
 */
export function offeringRowState(row, semesterCode, minimum = null) {
  const offering = row?.offering
  const mandatory = isRegularMandatoryCourse(row, semesterCode)
  const minimumEditable = !offering
    || (offering.status === 'closed' && governanceProposalEditable(offering.semester_offering_governance))
  const needsMinimum = minimumEditable && requiresSemesterOfferingMinimum(row, semesterCode)
  const base = { needsMinimum }

  if (!offering) {
    return {
      ...base,
      key: 'unsaved',
      group: 'prepare',
      tone: 'amber',
      label: 'لم تُحفظ بعد',
      hint: 'تُحفظ مع زر الحفظ أسفل الجدول.',
      action: null,
    }
  }

  if (offering.status === 'open') {
    return { ...base, key: 'open', group: 'open', tone: 'green', label: 'مفتوحة للتسجيل', hint: null, action: 'view' }
  }

  const governance = offering.semester_offering_governance
  const exception = currentException(offering)

  if (exception?.status === 'submitted' || exception?.status === 'approved') {
    return {
      ...base,
      key: 'exception-review',
      group: 'review',
      tone: 'sky',
      label: 'فتح استثنائي عند النائبين',
      hint: 'تُفتح المادة بعد موافقة النائب العلمي والنائب الإداري معًا.',
      action: 'view',
    }
  }

  if (governance?.status === 'submitted') {
    return {
      ...base,
      key: 'review',
      group: 'review',
      tone: 'sky',
      label: 'عند النائب العلمي',
      hint: instructorAssignmentsPendingApproval(offering)
        ? 'يعتمد النائب العلمي تكليف المدرس أولًا ثم الطرح.'
        : 'تُفتح المادة للتسجيل تلقائيًا بعد الاعتماد.',
      action: 'view',
    }
  }

  if (governance?.status === 'approved') {
    return {
      ...base,
      key: 'approved-closed',
      group: 'open',
      tone: 'slate',
      label: 'اعتُمدت ثم أُغلقت',
      hint: 'أُغلق التسجيل في هذه المادة بعد اعتمادها.',
      action: 'view',
    }
  }

  if (!governance || !governanceProposalEditable(governance)) {
    return { ...base, key: 'other', group: 'prepare', tone: 'slate', label: 'محفوظة', hint: null, action: 'view' }
  }

  const coverage = offering.instructor_coverage
  if (coverage?.components_defined === false) {
    return {
      ...base,
      key: 'components-undefined',
      group: 'teachers',
      tone: 'red',
      label: 'المادة بلا ساعات نظرية أو عملية',
      hint: 'لا يمكن تكليف مدرس أو إرسالها قبل أن يعرّف النائب العلمي ساعاتها في الكتالوج.',
      action: null,
    }
  }

  if (!instructorCoverageReadyToSend(offering)) {
    const returnedException = exception?.status === 'returned'
    return {
      ...base,
      key: mandatory ? 'needs-teacher-exception' : 'needs-teacher',
      group: returnedException ? 'returned' : 'teachers',
      tone: mandatory ? 'amber' : 'red',
      label: returnedException ? 'أُعيد طلب الفتح الاستثنائي' : instructorCoverageSummary(coverage),
      hint: returnedException
        ? (exception.reason ? `السبب: ${exception.reason}` : 'كلّف مدرسًا، أو أعد إرسال طلب الفتح الاستثنائي من التفاصيل.')
        : mandatory
          ? 'إن أرسلتها بلا مدرس تُرسل كطلب فتح استثنائي للنائبين.'
          : 'لن تُرسل حتى تكلّف لها مدرسًا.',
      action: 'assign',
    }
  }

  if (governance.status === 'returned') {
    return {
      ...base,
      key: 'returned',
      group: 'returned',
      tone: 'red',
      label: 'أعادها النائب العلمي',
      hint: governance.return_note ? `السبب: ${governance.return_note}` : 'عدّلها ثم أعد الإرسال.',
      action: 'resubmit',
    }
  }

  const pending = instructorAssignmentsPendingApproval(offering)
  return {
    ...base,
    key: 'ready',
    group: 'ready',
    tone: 'green',
    label: pending ? 'جاهزة — المدرس بانتظار النائب' : 'جاهزة للإرسال',
    hint: minimumMissing(row, semesterCode, minimum) ? 'أدخل الحد الأدنى للتسجيل قبل الإرسال.' : null,
    action: 'submit',
  }
}

export function groupCounts(rows, semesterCode, minimums = {}) {
  const counts = Object.fromEntries(ROW_GROUPS.map(group => [group.key, 0]))
  for (const row of rows ?? []) {
    const state = offeringRowState(row, semesterCode, minimums[row.program_course_id])
    counts[state.group] += 1
    counts.all += 1
  }
  return counts
}

/**
 * What "send" will do with each prepared row, decided before anything is sent
 * so the dean can confirm it. Mirrors the server: a row is submitted when every
 * required teacher is approved or proposed; a regular-semester mandatory course
 * without a teacher becomes an exceptional-opening request for both VPs.
 */
export function buildSendPlan(rows, semesterCode, minimums = {}) {
  const plan = { submit: [], exception: [], skipped: [] }
  for (const row of rows ?? []) {
    const offering = row?.offering
    if (!offering || offering.status !== 'closed') continue
    if (!governanceProposalEditable(offering.semester_offering_governance)) continue
    if (offering.instructor_coverage?.components_defined === false) {
      plan.skipped.push({ row, reason: 'بلا ساعات نظرية أو عملية' })
      continue
    }
    if (instructorCoverageReadyToSend(offering)) {
      if (minimumMissing(row, semesterCode, minimums[row.program_course_id])) {
        plan.skipped.push({ row, reason: 'ينقصها الحد الأدنى للتسجيل' })
      } else {
        plan.submit.push(row)
      }
      continue
    }
    if (isRegularMandatoryCourse(row, semesterCode)) {
      const existing = offering.exceptional_opening_request
      if (existing && !['returned', 'superseded'].includes(existing.status)) {
        plan.skipped.push({ row, reason: 'طلب الفتح الاستثنائي مرسل سابقًا' })
      } else {
        plan.exception.push(row)
      }
      continue
    }
    plan.skipped.push({ row, reason: 'اختيارية بلا مدرس' })
  }
  return plan
}

/**
 * Where the selected term stands, as five ordered steps. `current` is the first
 * step that is not done; each step names the row group it filters to.
 */
export function progressSteps(rows, semesterCode, registrationWindow = null, minimums = {}) {
  const states = (rows ?? []).map(row => offeringRowState(row, semesterCode, minimums[row.program_course_id]))
  const total = states.length
  const saved = states.filter(state => state.key !== 'unsaved').length
  const staffed = states.filter(state => !['unsaved', 'needs-teacher', 'needs-teacher-exception', 'components-undefined'].includes(state.key)).length
  const sent = states.filter(state => ['review', 'exception-review', 'open', 'approved-closed'].includes(state.key)).length
  const opened = states.filter(state => state.key === 'open').length

  const steps = [
    { key: 'prepare', title: 'اختيار المواد', value: total ? `${saved}/${total} محفوظة` : 'لم تُختر مواد', done: total > 0 && saved === total, filter: 'prepare' },
    { key: 'teachers', title: 'تكليف المدرسين', value: total ? `${staffed}/${total}` : '—', done: total > 0 && staffed === total, filter: 'teachers' },
    { key: 'send', title: 'الإرسال للاعتماد', value: total ? `${sent}/${total}` : '—', done: total > 0 && sent === total, filter: 'ready' },
    { key: 'approve', title: 'الاعتماد والفتح', value: total ? `${opened}/${total}` : '—', done: total > 0 && opened === total, filter: 'review' },
    { key: 'registration', title: 'تسجيل الطلاب', value: registrationWindowLabel(registrationWindow), done: registrationWindow?.state === 'open' || registrationWindow?.state === 'ended', filter: 'open' },
  ]
  const current = steps.find(step => !step.done)?.key ?? null
  return { steps, current }
}

/**
 * The published "course registration" window that applies to the semester:
 * none | upcoming | open | ended. Events come from /v1/academic-calendar/events.
 */
export function registrationWindowFor(events, semesterId, now = new Date()) {
  const relevant = (events ?? [])
    .filter(event => !event.cancelled && event.event_type?.event_type_code === 'course_registration')
    .filter(event => !semesterId || event.semester == null || String(event.semester.semester_id) === String(semesterId))
    .sort((a, b) => new Date(a.starts_at) - new Date(b.starts_at))
  if (relevant.length === 0) return { state: 'none', startsAt: null, endsAt: null }

  const time = new Date(now).getTime()
  const pick = relevant.find(event => new Date(event.ends_at).getTime() >= time) ?? relevant[relevant.length - 1]
  const startsAt = pick.starts_at
  const endsAt = pick.student_registration_ends_at || pick.ends_at
  const state = time < new Date(startsAt).getTime()
    ? 'upcoming'
    : time <= new Date(endsAt).getTime() ? 'open' : 'ended'
  return { state, startsAt, endsAt }
}

export function shortDate(iso) {
  return iso ? universityDateKey(iso) : '—'
}

export function registrationWindowLabel(window) {
  if (!window || window.state === 'none') return 'لم يُنشر موعد'
  if (window.state === 'upcoming') return `يبدأ ${shortDate(window.startsAt)}`
  if (window.state === 'open') return `جارٍ حتى ${shortDate(window.endsAt)}`
  return `انتهى ${shortDate(window.endsAt)}`
}

/**
 * Semester to preselect for a year: the one whose registration or study period
 * is running now, else the next one to start. Null when the calendar says nothing.
 */
export function suggestedSemesterId(events, now = new Date()) {
  const time = new Date(now).getTime()
  const candidates = (events ?? [])
    .filter(event => !event.cancelled && event.semester?.semester_id
      && ['course_registration', 'study_period'].includes(event.event_type?.event_type_code))
  const running = candidates.find(event => new Date(event.starts_at).getTime() <= time && new Date(event.ends_at).getTime() >= time)
  if (running) return String(running.semester.semester_id)
  const upcoming = candidates
    .filter(event => new Date(event.starts_at).getTime() > time)
    .sort((a, b) => new Date(a.starts_at) - new Date(b.starts_at))[0]
  return upcoming ? String(upcoming.semester.semester_id) : null
}
