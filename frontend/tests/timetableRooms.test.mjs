import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const source = path => readFile(new URL(`../src/${path}`, import.meta.url), 'utf8')

// rooms.js imports the API client, which needs the browser build; load the pure helpers only.
async function helpers() {
  const code = (await source('features/timetable/rooms.js')).replace(/^import .*$/m, 'const apiRequest = () => null')
  return import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`)
}

const buildings = [
  { building_id: 1, building_name: 'المبنى الرئيسي', rooms: [
    { room_id: 1, building_id: 1, room_type: 'hall', room_number: 3, status: 'active', equipment: 'بروجكتر' },
    { room_id: 2, building_id: 1, room_type: 'lab', room_number: 7, room_name: 'مخبر الكهرباء', status: 'needs_equipment' },
  ] },
  { building_id: 2, building_name: 'المبنى الثاني', rooms: [{ room_id: 3, building_id: 2, room_type: 'hall', room_number: 1, status: 'active', college_name: 'كلية الحقوق' }] },
]

test('rooms are filtered by building, type, status and text', async () => {
  const { filterRooms, roomLabel, daysLabel } = await helpers()
  assert.deepEqual(filterRooms(buildings).map(room => room.room_id), [1, 2, 3])
  assert.deepEqual(filterRooms(buildings, { building: '2' }).map(room => room.room_id), [3])
  assert.deepEqual(filterRooms(buildings, { type: 'hall' }).map(room => room.room_id), [1, 3])
  assert.deepEqual(filterRooms(buildings, { status: 'needs_equipment' }).map(room => room.room_id), [2])
  assert.deepEqual(filterRooms(buildings, { search: 'الحقوق' }).map(room => room.room_id), [3])
  assert.deepEqual(filterRooms(buildings, { search: 'قاعة 3' }).map(room => room.room_id), [1])
  assert.equal(roomLabel(buildings[0].rooms[0]), 'قاعة 3')
  assert.equal(daysLabel(null), 'أيام الدوام')
  assert.equal(daysLabel([5, 4]), 'الخميس، الجمعة')
})

test('the payload sends building and type only on create and empty fields as null', async () => {
  const { roomPayload } = await helpers()
  const form = { building_id: '1', room_type: 'hall', room_number: '', room_name: ' ', floor_number: '4', capacity: '', equipment: '', college_id: '', available_days: [4, 5], status: 'active' }
  const created = roomPayload(form, { creating: true })
  assert.deepEqual(created, { room_name: null, floor_number: 4, capacity: null, equipment: null, college_id: null, available_days: [4, 5], status: 'active', building_id: 1, room_type: 'hall' })
  const updated = roomPayload({ ...form, room_number: '9' }, { creating: false })
  assert.equal(updated.room_number, 9)
  assert.equal('building_id' in updated, false)
  assert.equal('room_type' in updated, false)
})

test('the director portal is routed, guarded by timetable.manage and has its own landing page', async () => {
  const app = await source('app/App.jsx')
  assert.match(app, /<ProtectedRoute permissions=\{\[PERMISSIONS\.timetableManage\]\}>\s*<DashboardLayout nav=\{timetableNav\}/)
  const auth = await source('features/auth/auth.js')
  assert.match(auth, /timetableManage: 'timetable\.manage'/)
  assert.match(auth, /hasRole\(ROLES\.administrativeAffairsDirector, user\)[^\n]*return '\/timetable'/)
})
