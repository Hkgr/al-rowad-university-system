import { useCallback, useEffect, useState } from 'react'
import { FaClock } from 'react-icons/fa'
import FilterBar from '../../../components/table/FilterBar'
import { UNIVERSITY_TIME_ZONE } from '../../academic-calendar/calendarUtils'
import { Notice, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import RoomWeekDialog from '../components/RoomWeekDialog'
import { fetchRoomMap, liveSlot, mapView, startTimes, universityNow } from '../roomMap'
import { COMPONENT_LABELS, dayLabel } from '../schedule'

const EMPTY_FILTERS = { search: '', building: '', college: '' }

export default function RoomMapPage() {
  const [data, setData] = useState(null)
  const [term, setTerm] = useState(null) // null: the server's default term
  const [picked, setPicked] = useState(null) // null: follow the clock
  const [now, setNow] = useState(() => new Date())
  const [filters, setFilters] = useState(EMPTY_FILTERS)
  const [openRoom, setOpenRoom] = useState(null) // { room, buildingName }
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    try {
      const response = await fetchRoomMap(term)
      setData(response.data)
      setError('')
    } catch (requestError) {
      setError(requestError.status === 403 ? 'هذه الصفحة غير متاحة لحسابك.' : requestError.message || 'تعذّر تحميل مخطط القاعات.')
    }
  }, [term])

  useEffect(() => {
    const timer = setTimeout(load, 0)
    return () => clearTimeout(timer)
  }, [load])

  // Keeps "now" moving so the map changes with each lecture.
  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), 30000)
    return () => clearInterval(timer)
  }, [])

  const days = data?.days ?? []
  const lectures = data?.lectures ?? []
  const live = days.length ? liveSlot(universityNow(now, UNIVERSITY_TIME_ZONE), days, lectures) : { day: null, time: null, running: false }
  const slot = picked ?? live
  const view = mapView(data?.buildings ?? [], lectures, { day: slot.day, time: slot.time, ...filters })
  const starts = startTimes(lectures, slot.day)
  const activeStart = starts.filter(start => start <= (slot.time ?? '')).at(-1)
  // Keeps the hour when changing the day, if that day has a lecture from then on.
  const pickDay = day => {
    const list = startTimes(lectures, day)
    setPicked({ day, time: list.find(start => start >= (slot.time ?? '')) ?? list[0] ?? null })
  }
  const busy = view.reduce((total, building) => total + building.rooms.filter(room => room.lectures.length).length, 0)
  const free = view.reduce((total, building) => total + building.rooms.filter(room => room.open && !room.lectures.length).length, 0)
  const colleges = [...new Set(lectures.map(lecture => lecture.college_name).filter(Boolean))].sort()
  const setFilter = key => value => setFilters(current => ({ ...current, [key]: value }))
  const pill = active => `px-3.5 py-1.5 rounded-[10px] border text-[12.5px] font-bold transition-colors ${active ? 'bg-primary text-white border-primary' : 'bg-white text-text-dark border-primary/20 hover:bg-primary/5'}`

  return (
    <div className="py-6 px-2" dir="rtl">
      {openRoom && <RoomWeekDialog room={openRoom.room} buildingName={openRoom.buildingName} lectures={lectures} days={days} onClose={() => setOpenRoom(null)} />}

      <div className="flex items-center justify-between mb-5 gap-3 flex-wrap">
        <div>
          <h2 className="text-[20px] font-black text-text-dark mb-[3px]">مخطط القاعات</h2>
          <p className="text-[12.5px] text-text-light">
            {!data ? 'جاري التحميل…' : [data.term?.label, slot.day ? dayLabel(slot.day) : null, slot.time ? `الساعة ${slot.time}` : null, `${busy} مشغولة · ${free} فارغة`].filter(Boolean).join(' — ')}
          </p>
        </div>
        <div className="flex items-center gap-2 flex-wrap">
          {(data?.terms.length ?? 0) > 1 && (
            <select aria-label="الفصل" className="py-2 px-3 border-[1.5px] border-primary/20 rounded-[10px] bg-white text-[13px] text-text-dark"
              value={data.term ? `${data.term.academic_year_id}-${data.term.semester_id}` : ''}
              onChange={event => setTerm(data.terms.find(item => `${item.academic_year_id}-${item.semester_id}` === event.target.value) ?? null)}>
              {data.terms.map(item => <option key={`${item.academic_year_id}-${item.semester_id}`} value={`${item.academic_year_id}-${item.semester_id}`}>{item.label}</option>)}
            </select>
          )}
          <button type="button" className={secondaryButton} onClick={() => setPicked(null)} disabled={picked === null}><span className="flex items-center gap-2"><FaClock /> الآن</span></button>
        </div>
      </div>

      {error && <div className="mb-4"><Notice tone="error">⚠ {error}</Notice></div>}
      {data && !data.ready && <div className="mb-4"><Notice tone="warning">جدول الدوام لم يُفعَّل بعد.</Notice></div>}
      {data?.ready && !data.term && <div className="mb-4"><Notice tone="info">لم يُسجَّل جدول دوام بعد.</Notice></div>}
      {data?.term && picked === null && !live.running && <div className="mb-4"><Notice tone="info">لا توجد محاضرة جارية الآن؛ المعروض أقرب محاضرة.</Notice></div>}

      {data?.ready && data.term && (
        <>
          <div className="flex gap-2 flex-wrap mb-2" role="group" aria-label="اليوم">
            {days.map(day => <button key={day} type="button" aria-pressed={day === slot.day} className={pill(day === slot.day)} onClick={() => pickDay(day)}>{dayLabel(day)}</button>)}
          </div>
          <div className="flex gap-2 flex-wrap mb-4 items-center" role="group" aria-label="الساعة">
            {starts.length === 0 && <span className="text-[12.5px] text-text-light">لا توجد محاضرات في هذا اليوم.</span>}
            {starts.map(start => (
              <button key={start} type="button" aria-pressed={start === activeStart} className={pill(start === activeStart)} onClick={() => setPicked({ day: slot.day, time: start })}>
                <span dir="ltr">{start}</span>
              </button>
            ))}
          </div>
        </>
      )}

      {data?.ready && (
        <FilterBar
          search={{ value: filters.search, onChange: setFilter('search'), placeholder: 'ابحث برقم القاعة أو المادة أو المدرس أو القسم…' }}
          filters={[
            { key: 'building', value: filters.building, onChange: setFilter('building'), placeholder: 'كل الأبنية', minWidth: 190, options: data.buildings.map(item => ({ value: String(item.building_id), label: item.building_name })) },
            { key: 'college', value: filters.college, onChange: setFilter('college'), placeholder: 'كل الكليات', minWidth: 220, options: colleges.map(name => ({ value: name, label: name })) },
          ]}
          hasActiveFilters={Boolean(filters.search || filters.building || filters.college)}
          onClear={() => setFilters(EMPTY_FILTERS)}
        />
      )}

      {data?.ready && view.length === 0 && <Notice tone="info">لا توجد قاعات مطابقة.</Notice>}

      {view.map(building => (
        <section key={building.building_id} className="mb-6">
          <h3 className="text-[15px] font-black text-text-dark mb-3">{building.building_name}</h3>
          <div className="grid gap-3 grid-cols-[repeat(auto-fill,minmax(230px,1fr))]">
            {building.rooms.map(room => (
              <button key={room.room_id} type="button" onClick={() => setOpenRoom({ room, buildingName: building.building_name })}
                className={`text-right rounded-[14px] border bg-white px-4 py-3 transition-colors hover:border-primary ${room.lectures.length ? 'border-primary/40' : 'border-primary/12'}`}>
                <div className="flex items-center justify-between gap-2 mb-1.5">
                  <span className="text-[14px] font-black text-text-dark">{room.label}</span>
                  <span className={`text-[10.5px] font-bold px-2 py-0.5 rounded-full ${room.lectures.length ? 'bg-primary text-white' : room.open ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600'}`}>
                    {room.lectures.length ? 'مشغولة' : room.open ? 'فارغة' : 'غير متاحة اليوم'}
                  </span>
                </div>
                {room.room_name && <div className="text-[11.5px] text-text-light mb-1">{room.room_name}</div>}
                {room.lectures.map(lecture => (
                  <div key={lecture.timetable_entry_id} className="mt-2 border-t border-primary/10 pt-2 text-[12px]">
                    <div className="font-bold text-text-dark">{lecture.course_name}</div>
                    <div className="text-text-light" dir="ltr">{lecture.start_time} – {lecture.end_time}</div>
                    <div className="text-text-gray">{lecture.teacher_name ?? 'المدرس لم يحدد'}</div>
                    <div className="text-text-light">{[lecture.college_name, lecture.department_name].filter(Boolean).join(' — ')}</div>
                    <div className="text-text-light">{[lecture.level ? `السنة ${lecture.level}` : null, lecture.component_type === 'practical' ? COMPONENT_LABELS.practical : null, lecture.group_label].filter(Boolean).join(' · ')}</div>
                  </div>
                ))}
                {room.status === 'needs_equipment' && <div className="mt-2 text-[11px] font-bold text-amber-700">بحاجة تجهيز</div>}
              </button>
            ))}
          </div>
        </section>
      ))}
    </div>
  )
}
