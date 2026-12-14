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

test('a year uses its own times when it has them, and keeps columns its lectures still use', async () => {
  const { periodsFor, gridPeriods } = await helpers()
  const own = [{ period_number: 1, start_time: '11:00', end_time: '12:00' }]
  const usual = [{ period_number: 1, start_time: '09:00', end_time: '10:00' }]
  const week = { default_periods: usual, year_periods: { 2: own, 0: own } }
  assert.equal(periodsFor(week, 1), usual)
  assert.equal(periodsFor(week, 2), own)
  assert.equal(periodsFor(week, 'other'), own)
  const late = entry({ period_number: 3, start_time: '13:00', end_time: '14:00' })
  assert.deepEqual(gridPeriods(usual, [late], 1).map(period => period.period_number), [1, 3])
  assert.deepEqual(gridPeriods(usual, [late], 2).map(period => period.period_number), [1])
})

test('the export has one row per day and one column per year and period, like the paper sheet', async () => {
  const { exportTable } = await helpers()
  const nine = { period_number: 1, start_time: '09:00', end_time: '10:00' }
  const eleven = { period_number: 1, start_time: '11:00', end_time: '12:00' }
  const periodsOf = key => (key === 1 ? [nine, { period_number: 2, start_time: '10:00', end_time: '11:00' }] : [eleven])
  const table = exportTable({ entries: [entry(), entry({ component_type: 'practical', group_label: 'أ' })], days: [2, 3], periodsOf, tabs: [{ key: 1, label: 'السنة 1' }, { key: 2, label: 'السنة 2' }] })
  assert.deepEqual(table.columns.map(column => column.header), ['اليوم', 'السنة 1 - م1 (09:00–10:00)', 'السنة 1 - م2 (10:00–11:00)', 'السنة 2 - م1 (11:00–12:00)'])
  assert.equal(table.rows.length, 2)
  assert.equal(table.columns[0].value(table.rows[0]), 'الثلاثاء')
  assert.equal(table.columns[1].value(table.rows[0]), 'محاسبة - د. أحمد - قاعة 1 / محاسبة - أ - عملي - د. أحمد - قاعة 1')
  assert.equal(table.columns[1].value(table.rows[1]), '')
})
