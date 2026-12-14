import { apiRequest } from '../../services/apiClient.js'

export const ROOM_TYPE_LABELS = { amphitheater: 'مدرج', hall: 'قاعة', lab: 'مخبر' }

export const ROOM_STATUS_LABELS = {
  active: 'جاهزة',
  needs_equipment: 'بحاجة تجهيز',
  inactive: 'غير مستخدمة',
}

// ISO weekdays, listed in the order of the university week (Tuesday first).
export const WEEKDAYS = [
  { value: 2, label: 'الثلاثاء' },
  { value: 3, label: 'الأربعاء' },
  { value: 4, label: 'الخميس' },
  { value: 5, label: 'الجمعة' },
  { value: 6, label: 'السبت' },
  { value: 7, label: 'الأحد' },
  { value: 1, label: 'الاثنين' },
]

export const roomLabel = room => `${ROOM_TYPE_LABELS[room.room_type] ?? room.room_type} ${room.room_number}`

export function daysLabel(days) {
  if (!days?.length) return 'أيام الدوام'
  return WEEKDAYS.filter(day => days.includes(day.value)).map(day => day.label).join('، ')
}

// Rooms of every building as one flat, filtered list (building order is kept).
export function filterRooms(buildings, { building = '', type = '', status = '', search = '' } = {}) {
  const needle = search.trim().toLowerCase()
  return buildings.flatMap(item => (item.rooms ?? []).map(room => ({ ...room, building_name: item.building_name })))
    .filter(room => !building || String(room.building_id) === String(building))
    .filter(room => !type || room.room_type === type)
    .filter(room => !status || room.status === status)
    .filter(room => !needle || [roomLabel(room), room.room_name, room.equipment, room.college_name]
      .some(value => String(value ?? '').toLowerCase().includes(needle)))
}

// Payload for create/update. Empty text fields are sent as null; the building and
// type are only sent when the room is created (the server keeps them fixed).
export function roomPayload(form, { creating }) {
  const number = value => (String(value ?? '').trim() === '' ? null : Number(value))
  const text = value => String(value ?? '').trim() || null
  const payload = {
    room_name: text(form.room_name),
    floor_number: number(form.floor_number),
    capacity: number(form.capacity),
    equipment: text(form.equipment),
    college_id: number(form.college_id),
    available_days: form.available_days,
    status: form.status,
  }
  if (String(form.room_number ?? '').trim() !== '') payload.room_number = Number(form.room_number)
  if (creating) {
    payload.building_id = Number(form.building_id)
    payload.room_type = form.room_type
  }
  return payload
}

export const fetchRooms = () => apiRequest('/v1/timetable/rooms')
export const createRoom = body => apiRequest('/v1/timetable/rooms', { method: 'POST', body: JSON.stringify(body) })
export const updateRoom = (id, body) => apiRequest(`/v1/timetable/rooms/${id}`, { method: 'PUT', body: JSON.stringify(body) })
