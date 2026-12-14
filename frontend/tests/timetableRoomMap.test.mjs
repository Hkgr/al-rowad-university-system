import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const source = path => readFile(new URL(`../src/${path}`, import.meta.url), 'utf8')

// The helpers import the browser API client; load them with it stubbed out.
async function helpers() {
  const code = (await source('features/timetable/roomMap.js')).replace(/^import .*$/m, 'const apiRequest = () => null')
  return import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`)
}

const days = [2, 3, 4, 5, 6]
const at = (start_time, end_time, extra = {}) => ({ room_id: 1, day_of_week: 2, start_time, end_time, ...extra })

test('"now" is read in the university time zone and falls back to the nearest lecture', async () => {
  const { universityNow, liveSlot, startTimes } = await helpers()
  // Tuesday 2026-12-15 06:30 UTC is 09:30 in Damascus.
  assert.deepEqual(universityNow(new Date('2026-12-15T06:30:00Z'), 'Asia/Damascus'), { day: 2, time: '09:30' })
  const lectures = [at('11:00', '12:30'), at('09:00', '10:30'), at('09:00', '10:30', { room_id: 2 })]
  assert.deepEqual(startTimes(lectures, 2), ['09:00', '11:00'])
  assert.deepEqual(liveSlot({ day: 2, time: '09:30' }, days, lectures), { day: 2, time: '09:30', running: true })
  assert.deepEqual(liveSlot({ day: 2, time: '10:35' }, days, lectures), { day: 2, time: '11:00', running: false })
  assert.deepEqual(liveSlot({ day: 2, time: '18:00' }, days, lectures), { day: 2, time: '11:00', running: false })
  assert.deepEqual(liveSlot({ day: 3, time: '09:30' }, days, lectures), { day: 3, time: null, running: false })
  // Sunday and Monday are off: show Tuesday.
  assert.deepEqual(liveSlot({ day: 7, time: '09:30' }, days, lectures), { day: 2, time: '09:00', running: false })
  assert.deepEqual(liveSlot({ day: 1, time: '09:30' }, days, lectures), { day: 2, time: '09:00', running: false })
})

test('rooms show what runs at the chosen hour and filter by building, college and text', async () => {
  const { mapView } = await helpers()
  const buildings = [{ building_id: 1, building_name: 'الرئيسي', rooms: [{ room_id: 1, label: 'قاعة 1', available_days: null }, { room_id: 2, label: 'قاعة 9', available_days: [4, 5] }] }]
  const lectures = [at('09:00', '10:30', { course_name: 'محاسبة', teacher_name: 'أحمد', college_name: 'كلية الإدارة', department_name: 'المحاسبة' })]
  const view = extra => mapView(buildings, lectures, { day: 2, time: '10:00', ...extra })
  assert.deepEqual(view({})[0].rooms.map(room => [room.label, room.lectures.length, room.open]), [['قاعة 1', 1, true], ['قاعة 9', 0, false]])
  assert.equal(view({ time: '10:30' })[0].rooms[0].lectures.length, 0)
  assert.equal(view({ time: null })[0].rooms[0].lectures.length, 0)
  assert.deepEqual(view({ college: 'كلية الإدارة' })[0].rooms.map(room => room.room_id), [1])
  assert.deepEqual(view({ search: 'أحمد' })[0].rooms.map(room => room.room_id), [1])
  assert.deepEqual(view({ search: 'قاعة 9' })[0].rooms.map(room => room.room_id), [2])
  assert.deepEqual(view({ building: '2' }), [])
})

test('every sidebar offers the map except the confined ministry portal, and the page is read only', async () => {
  const layout = await source('components/layout/DashboardLayout.jsx')
  assert.match(layout, /hasRole\(ROLES\.ministryObserver, user\) \? nav : \[\.\.\.nav, roomMapNav\]/)
  const app = await source('app/App.jsx')
  assert.match(app, /<ProtectedRoute><RoomMapLayout \/><\/ProtectedRoute>[\s\S]*?path="\/room-map"/)
  const page = await source('features/timetable/pages/RoomMapPage.jsx')
  assert.doesNotMatch(page, /method:|addEntry|removeEntry|savePeriods|createRoom|updateRoom/)
})
