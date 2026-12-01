// Presentation rules for the dean's registration-request queue. The server
// decides every action; these helpers only shape what one row shows.

export const STATUS_TONES = Object.freeze({
  submitted: 'bg-sky-500/10 text-sky-800 border-sky-500/20',
  returned: 'bg-amber-500/10 text-amber-800 border-amber-500/20',
  approved: 'bg-green-500/10 text-green-700 border-green-500/20',
  expired: 'bg-slate-500/10 text-slate-600 border-slate-500/25',
  draft: 'bg-slate-500/10 text-slate-600 border-slate-500/25',
})

export const STATUS_LABELS = Object.freeze({
  submitted: 'بانتظار المراجعة',
  returned: 'أعيد للتعديل',
  approved: 'معتمد',
  draft: 'مسودة',
  expired: 'انتهت المهلة دون اعتماد',
  superseded: 'استُبدل بطلب أحدث',
})

const numberOrNull = value => (value === null || value === undefined || value === '' ? null : Number(value))

/**
 * Hours as one figure: what this request adds, and where the student lands
 * against the maximum. `over` is true when the projection exceeds the maximum.
 */
export function requestHours(kindKey, row) {
  const hours = row?.hours ?? {}
  const snapshot = hours.approved_snapshot ?? {}
  const projected = numberOrNull(snapshot.projected_hours_at_approval ?? hours.projected_hours)
  const max = numberOrNull(snapshot.max_allowed_hours_at_approval ?? hours.max_allowed_hours)
  let main
  let unit
  if (kindKey === 'replacement') {
    main = row?.items?.length ?? 0
    unit = 'بديل'
  } else if (kindKey === 'modification') {
    main = numberOrNull(hours.change_hours) ?? 0
    unit = 'ساعة تغيير'
  } else {
    main = numberOrNull(snapshot.request_hours_at_approval ?? hours.request_hours) ?? 0
    unit = 'ساعة'
  }
  return {
    main,
    unit,
    projected,
    max,
    over: projected !== null && max !== null && projected > max,
    ratio: projected !== null && max ? Math.min(1, projected / max) : null,
  }
}

/** Advisor decision deadline: open/closed, and "urgent" inside the last 24 hours. */
export function decisionDeadline(row, now = new Date()) {
  const calendar = row?.registration_calendar ?? {}
  const endsAt = calendar.advisor_approval_ends_at ?? null
  if (!endsAt) return { endsAt: null, open: calendar.advisor_decision_open === true, urgent: false, hoursLeft: null }
  const left = (new Date(endsAt).getTime() - new Date(now).getTime()) / 3_600_000
  const open = calendar.advisor_decision_open === true && left > 0
  return {
    endsAt,
    open,
    urgent: open && left <= 24,
    hoursLeft: Number.isFinite(left) ? Math.max(0, Math.ceil(left)) : null,
  }
}

/**
 * When every listed request belongs to the same term and decision deadline,
 * it is shown once above the list instead of repeated on every row.
 */
export function sharedTerm(rows) {
  if (!rows?.length) return null
  const signature = row => [
    row?.academic_year?.year_name ?? '',
    row?.semester?.semester_name ?? '',
    row?.registration_calendar?.phase ?? '',
    row?.registration_calendar?.advisor_approval_ends_at ?? '',
  ].join('|')
  const first = signature(rows[0])
  if (!rows.every(row => signature(row) === first)) return null
  return {
    yearName: rows[0].academic_year?.year_name ?? null,
    semesterName: rows[0].semester?.semester_name ?? null,
    calendar: rows[0].registration_calendar ?? null,
  }
}

export function matchesStudent(row, needle) {
  const text = String(needle ?? '').trim()
  if (!text) return true
  return [row?.student?.student_number, row?.student?.full_name, row?.student?.program?.program_name]
    .filter(Boolean)
    .join(' ')
    .includes(text)
}
