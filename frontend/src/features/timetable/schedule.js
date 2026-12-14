import { apiRequest } from '../../services/apiClient.js'
import { WEEKDAYS } from './rooms.js'

export const COMPONENT_LABELS = { theoretical: 'نظري', practical: 'عملي' }

export const dayLabel = day => WEEKDAYS.find(item => item.value === day)?.label ?? String(day)

// Study years shown as tabs: 1–4 always (like the paper sheet), more only if used.
// "other" holds courses that are not found in their program's plan.
export function levelTabs(offerings, entries) {
  const used = [...offerings, ...entries].map(item => item.level)
  const highest = Math.max(4, ...used.filter(Boolean))
  const tabs = Array.from({ length: highest }, (_, index) => ({ key: index + 1, label: `السنة ${index + 1}` }))
  if (used.some(level => !level)) tabs.push({ key: 'other', label: 'خارج الخطة' })
  return tabs
}

export const inLevel = (item, level) => (level === 'other' ? !item.level : item.level === level)

export const cellEntries = (entries, level, day, period) => entries
  .filter(entry => inLevel(entry, level) && entry.day_of_week === day && entry.period_number === period)

// Rooms that may hold a lecture of this college on this day.
export const roomsForDay = (rooms, day, collegeId) => rooms
  .filter(room => room.college_id === null || String(room.college_id) === String(collegeId))
  .filter(room => !room.available_days || room.available_days.includes(day))

const lectureText = entry => [
  entry.course_name,
  entry.group_label,
  entry.component_type === 'practical' ? 'عملي' : null,
  entry.teacher_name,
  entry.room_label?.split(' — ')[0],
].filter(Boolean).join(' - ')

// Each study year may have its own lecture times (0 = courses outside the plan);
// the others use the default ones.
export const yearKey = level => (level === 'other' ? 0 : level)
export const periodsFor = (week, level) => week.year_periods?.[yearKey(level)] ?? week.default_periods ?? []

// The columns of a year: its periods, and any period only its lectures still use.
export function gridPeriods(periods, entries, level) {
  const columns = new Map(periods.map(period => [period.period_number, period]))
  entries.filter(entry => inLevel(entry, level) && !columns.has(entry.period_number))
    .forEach(({ period_number, start_time, end_time }) => columns.set(period_number, { period_number, start_time, end_time }))
  return [...columns.values()].sort((a, b) => a.period_number - b.period_number)
}

// The printed/exported layout: one row per day, one column per year and period.
export function exportTable({ entries, days, periodsOf, tabs }) {
  const columns = [{ header: 'اليوم', value: row => dayLabel(row.day) }]
  tabs.forEach(tab => gridPeriods(periodsOf(tab.key), entries, tab.key).forEach(period => columns.push({
    header: `${tab.label} - م${period.period_number} (${period.start_time}–${period.end_time})`,
    value: row => cellEntries(entries, tab.key, row.day, period.period_number).map(lectureText).join(' / '),
  })))
  return { columns, rows: days.map(day => ({ day })) }
}

export const fetchOptions = () => apiRequest('/v1/timetable/options')
export const fetchWeek = params => apiRequest(`/v1/timetable/entries?${new URLSearchParams(params)}`)
export const addEntry = body => apiRequest('/v1/timetable/entries', { method: 'POST', body: JSON.stringify(body) })
export const removeEntry = id => apiRequest(`/v1/timetable/entries/${id}`, { method: 'DELETE' })
export const savePeriods = body => apiRequest('/v1/timetable/periods', { method: 'PUT', body: JSON.stringify(body) })
