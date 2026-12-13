import { apiRequest } from '../../services/apiClient.js'

const ISO_DAYS = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 }

// Weekday (ISO) and HH:MM at the university, whatever the viewer's own clock zone is.
export function universityNow(date, timeZone) {
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
    .formatToParts(date).map(part => [part.type, part.value]))
  return { day: ISO_DAYS[parts.weekday], time: `${parts.hour}:${parts.minute}` }
}

export const runningPeriod = (periods, time) => periods.find(period => period.start_time <= time && time < period.end_time) ?? null

// What to show when the viewer has not picked a time: the lecture running now,
// otherwise the next one today, otherwise the last; on a day off, the next university day.
export function liveSlot(now, days, periods) {
  if (!days.includes(now.day)) {
    const nextDay = days.find(day => day > now.day) ?? days[0]
    return { day: nextDay, period: periods[0]?.period_number ?? null, running: false }
  }
  const current = runningPeriod(periods, now.time)
  const chosen = current ?? periods.find(period => period.start_time > now.time) ?? periods.at(-1)
  return { day: now.day, period: chosen?.period_number ?? null, running: Boolean(current) }
}

export const lecturesAt = (lectures, roomId, day, period) => lectures
  .filter(lecture => lecture.room_id === roomId && lecture.day_of_week === day && lecture.period_number === period)

// Buildings with the rooms that match the filters for the shown time.
export function mapView(buildings, lectures, { day, period, building = '', college = '', search = '' }) {
  const needle = search.trim().toLowerCase()
  return buildings
    .filter(item => !building || String(item.building_id) === String(building))
    .map(item => ({
      ...item,
      rooms: item.rooms.map(room => ({
        ...room,
        open: !room.available_days || room.available_days.includes(day),
        lectures: lecturesAt(lectures, room.room_id, day, period),
      }))
        .filter(room => !college || room.lectures.some(lecture => lecture.college_name === college))
        .filter(room => !needle || [room.label, room.room_name, ...room.lectures.flatMap(lecture => [lecture.course_name, lecture.course_code, lecture.teacher_name, lecture.department_name])]
          .some(value => String(value ?? '').toLowerCase().includes(needle))),
    }))
    .filter(item => item.rooms.length > 0)
}

export const fetchRoomMap = term => apiRequest(term
  ? `/v1/timetable/room-map?academic_year_id=${term.academic_year_id}&semester_id=${term.semester_id}`
  : '/v1/timetable/room-map')
