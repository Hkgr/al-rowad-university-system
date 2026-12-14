import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const source = path => readFile(new URL(`../src/${path}`, import.meta.url), 'utf8')
const asModule = code => `data:text/javascript;base64,${Buffer.from(code).toString('base64')}`

// The helpers import the browser API client; load them with it stubbed out.
async function helpers() {
  const stub = code => code.replace(/^import \{ apiRequest \} .*$/m, 'const apiRequest = () => null')
  const rooms = asModule(stub(await source('features/timetable/rooms.js')))
  const schedule = stub(await source('features/timetable/schedule.js')).replace("'./rooms.js'", `'${rooms}'`)
  return import(asModule(schedule))
}

const entry = extra => ({ course_name: 'محاسبة', teacher_name: 'د. أحمد', room_label: 'قاعة 1 — المبنى الرئيسي', component_type: 'theoretical', group_label: null, level: 1, day_of_week: 2, period_number: 1, ...extra })

test('years 1 to 4 are always tabs, more years and out-of-plan courses only when used', async () => {
  const { levelTabs, inLevel } = await helpers()
  assert.deepEqual(levelTabs([], []).map(tab => tab.key), [1, 2, 3, 4])
  assert.deepEqual(levelTabs([{ level: 5 }], [{ level: null }]).map(tab => tab.key), [1, 2, 3, 4, 5, 'other'])
  assert.equal(inLevel({ level: null }, 'other'), true)
  assert.equal(inLevel({ level: 2 }, 1), false)
})

test('a cell shows the lectures of its year, day and period, and rooms follow college and day', async () => {
  const { cellEntries, roomsForDay } = await helpers()
  const entries = [entry(), entry({ level: 2 }), entry({ period_number: 2 })]
  assert.equal(cellEntries(entries, 1, 2, 1).length, 1)
  const rooms = [{ room_id: 1, college_id: null, available_days: null }, { room_id: 2, college_id: 7, available_days: null }, { room_id: 3, college_id: null, available_days: [4, 5] }]
  assert.deepEqual(roomsForDay(rooms, 2, '1').map(room => room.room_id), [1])
  assert.deepEqual(roomsForDay(rooms, 4, '7').map(room => room.room_id), [1, 2, 3])
})

test('the export has one row per day and one column per year and period, like the paper sheet', async () => {
  const { exportTable } = await helpers()
  const table = exportTable({ entries: [entry(), entry({ component_type: 'practical', group_label: 'أ' })], days: [2, 3], periods: [{ period_number: 1 }, { period_number: 2 }], tabs: [{ key: 1, label: 'السنة 1' }, { key: 2, label: 'السنة 2' }] })
  assert.deepEqual(table.columns.map(column => column.header), ['اليوم', 'السنة 1 - م1', 'السنة 1 - م2', 'السنة 2 - م1', 'السنة 2 - م2'])
  assert.equal(table.rows.length, 2)
  assert.equal(table.columns[0].value(table.rows[0]), 'الثلاثاء')
  assert.equal(table.columns[1].value(table.rows[0]), 'محاسبة - د. أحمد - قاعة 1 / محاسبة - أ - عملي - د. أحمد - قاعة 1')
  assert.equal(table.columns[1].value(table.rows[1]), '')
})
