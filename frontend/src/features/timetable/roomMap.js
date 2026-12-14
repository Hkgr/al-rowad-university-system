import { apiRequest } from '../../services/apiClient.js'

const ISO_DAYS = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 }

// Weekday (ISO) and HH:MM at the university, whatever the viewer's own clock zone is.
export function universityNow(date, timeZone) {
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
    .formatToParts(date).map(part => [part.type, part.value]))
  return { day: ISO_DAYS[parts.weekday], time: `${parts.hour}:${parts.minute}` }
}

// Years keep their own lecture times, so the map follows the clock, not lecture numbers.
export const startTimes = (lectures, day) => [...new Set(lectures.filter(lecture => lecture.day_of_week === day).map(lecture => lecture.start_time))].sort()

const runsAt = (lecture, time) => lecture.start_time <= time && time < lecture.end_time

// What to show when the viewer has not picked a time: what is running now,
// otherwise the next start today, otherwise the last; on a day off, the next university day.
export function liveSlot(now, days, lectures) {
  if (!days.includes(now.day)) {
    const nextDay = days.find(day => day > now.day) ?? days[0]
    return { day: nextDay, time: startTimes(lectures, nextDay)[0] ?? null, running: false }
  }
  if (lectures.some(lecture => lecture.day_of_week === now.day && runsAt(lecture, now.time))) {
    return { day: now.day, time: now.time, running: true }
  }
  const starts = startTimes(lectures, now.day)
  return { day: now.day, time: starts.find(start => start > now.time) ?? starts.at(-1) ?? null, running: false }
}

export const lecturesAt = (lectures, roomId, day, time) => lectures
  .filter(lecture => lecture.room_id === roomId && lecture.day_of_week === day && runsAt(lecture, time ?? ''))

// Buildings with the rooms that match the filters for the shown time.
export function mapView(buildings, lectures, { day, time, building = '', college = '', search = '' }) {
  const needle = search.trim().toLowerCase()
  return buildings
    .filter(item => !building || String(item.building_id) === String(building))
    .map(item => ({
      ...item,
      rooms: item.rooms.map(room => ({
        ...room,
        open: !room.available_days || room.available_days.includes(day),
        lectures: lecturesAt(lectures, room.room_id, day, time),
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
