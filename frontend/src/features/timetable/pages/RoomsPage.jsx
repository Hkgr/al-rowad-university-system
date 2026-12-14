import { useCallback, useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { FaDoorOpen, FaPen, FaPlus, FaSave, FaSpinner } from 'react-icons/fa'
import DataTable from '../../../components/table/DataTable'
import FilterBar from '../../../components/table/FilterBar'
import { clearIdentity } from '../../auth/auth'
import { Dialog, Field, Notice, headerButton, inputClass, primaryButton, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import {
  ROOM_STATUS_LABELS, ROOM_TYPE_LABELS, WEEKDAYS,
  createRoom, daysLabel, fetchRooms, filterRooms, roomLabel, roomPayload, updateRoom,
} from '../rooms'

const PER_PAGE = 15
const STATUS_STYLES = {
  active: 'bg-green-100 text-green-700',
  needs_equipment: 'bg-amber-100 text-amber-800',
  inactive: 'bg-gray-100 text-gray-600',
}

function formFor(room, data) {
  return {
    building_id: room?.building_id ?? data.buildings[0]?.building_id ?? '',
    room_type: room?.room_type ?? 'hall',
    room_number: room?.room_number ?? '',
    room_name: room?.room_name ?? '',
    floor_number: room?.floor_number ?? '',
    capacity: room?.capacity ?? '',
    equipment: room?.equipment ?? '',
    college_id: room?.college_id ?? '',
    available_days: room?.available_days ?? data.university_days,
    status: room?.status ?? 'active',
  }
}

function RoomDialog({ room, data, onClose, onSaved }) {
  const creating = !room
  const [form, setForm] = useState(() => formFor(room, data))
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const set = (key, value) => setForm(current => ({ ...current, [key]: value }))

  function toggleDay(day) {
    set('available_days', form.available_days.includes(day)
      ? form.available_days.filter(item => item !== day)
      : [...form.available_days, day])
  }

  async function submit(event) {
    event.preventDefault()
    if (!form.available_days.length) {
      setError('اختر يومًا واحدًا على الأقل، أو اجعل حالة القاعة «غير مستخدمة».')
      return
    }
    setSaving(true); setError(''); setFieldErrors({})
    try {
      const payload = roomPayload(form, { creating })
      await (creating ? createRoom(payload) : updateRoom(room.room_id, payload))
      onSaved(creating ? 'تمت إضافة القاعة.' : 'تم حفظ بيانات القاعة.')
    } catch (requestError) {
      const errors = requestError.details ?? {}
      setFieldErrors(Object.fromEntries(Object.entries(errors).map(([key, messages]) => [key, messages?.[0]])))
      setError(requestError.message || 'تعذّر حفظ القاعة.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <Dialog
      title={creating ? 'إضافة قاعة أو مخبر' : `تعديل ${roomLabel(room)} — ${room.building_name}`}
      onClose={onClose}
      as="form"
      onSubmit={submit}
      footer={(
        <>
          <button type="button" className={secondaryButton} onClick={onClose} disabled={saving}>إلغاء</button>
          <button type="submit" className={primaryButton} disabled={saving}>
            {saving ? <FaSpinner className="animate-spin text-[11px]" /> : <FaSave className="text-[11px]" />} حفظ
          </button>
        </>
      )}
    >
      <div className="px-6 py-4 space-y-3">
        <div className="grid grid-cols-2 gap-3 max-[560px]:grid-cols-1">
          {creating && (
            <>
              <Field label="البناء *" error={fieldErrors.building_id}>
                <select className={`${inputClass} mt-1`} value={form.building_id} onChange={e => set('building_id', e.target.value)} required>
                  {data.buildings.map(building => <option key={building.building_id} value={building.building_id}>{building.building_name}</option>)}
                </select>
              </Field>
              <Field label="النوع *" error={fieldErrors.room_type}>
                <select className={`${inputClass} mt-1`} value={form.room_type} onChange={e => set('room_type', e.target.value)}>
                  {Object.entries(ROOM_TYPE_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
              </Field>
            </>
          )}
          <Field label="الرقم" error={fieldErrors.room_number} hint={creating ? 'إذا تركته فارغًا يأخذ الرقم التالي تلقائيًا.' : undefined}>
            <input className={`${inputClass} mt-1`} type="number" min="1" max="999" value={form.room_number} onChange={e => set('room_number', e.target.value)} required={!creating} />
          </Field>
          <Field label="الاسم (اختياري)" error={fieldErrors.room_name}>
            <input className={`${inputClass} mt-1`} value={form.room_name} onChange={e => set('room_name', e.target.value)} placeholder="مثال: مخبر الحاسوب" />
          </Field>
          <Field label="الطابق" error={fieldErrors.floor_number}>
            <input className={`${inputClass} mt-1`} type="number" min="-2" max="30" value={form.floor_number} onChange={e => set('floor_number', e.target.value)} />
          </Field>
          <Field label="السعة (عدد الطلاب)" error={fieldErrors.capacity}>
            <input className={`${inputClass} mt-1`} type="number" min="1" max="5000" value={form.capacity} onChange={e => set('capacity', e.target.value)} />
          </Field>
          <Field label="مخصصة لكلية" error={fieldErrors.college_id}>
            <select className={`${inputClass} mt-1`} value={form.college_id} onChange={e => set('college_id', e.target.value)}>
              <option value="">مشتركة لكل الكليات</option>
              {data.colleges.map(college => <option key={college.college_id} value={college.college_id}>{college.college_name}</option>)}
            </select>
          </Field>
          <Field label="الحالة" error={fieldErrors.status}>
            <select className={`${inputClass} mt-1`} value={form.status} onChange={e => set('status', e.target.value)}>
              {Object.entries(ROOM_STATUS_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </select>
          </Field>
          <Field label="التجهيزات" error={fieldErrors.equipment} wide>
            <input className={`${inputClass} mt-1`} value={form.equipment} onChange={e => set('equipment', e.target.value)} placeholder="شاشة عرض، بروجكتر…" />
          </Field>
        </div>
        <fieldset>
          <legend className="text-[11.5px] font-bold text-text-dark mb-1">أيام توفر القاعة للجامعة</legend>
          <div className="flex flex-wrap gap-3">
            {WEEKDAYS.map(day => (
              <label key={day.value} className="flex items-center gap-1.5 text-[12.5px] text-text-dark">
                <input type="checkbox" className="accent-[#569933]" checked={form.available_days.includes(day.value)} onChange={() => toggleDay(day.value)} />
                {day.label}
              </label>
            ))}
          </div>
          <p className="mt-1 text-[11px] text-text-light">الافتراضي أيام دوام الجامعة (الثلاثاء إلى السبت). قاعات الطابق الرابع مثلًا: الخميس والجمعة فقط.</p>
        </fieldset>
        {error && <Notice tone="error">⚠ {error}</Notice>}
      </div>
    </Dialog>
  )
}

export default function RoomsPage() {
  const navigate = useNavigate()
  const [data, setData] = useState({ ready: true, buildings: [], colleges: [], university_days: [] })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [filters, setFilters] = useState({ search: '', building: '', type: '', status: '' })
  const [page, setPage] = useState(1)
  const [editor, setEditor] = useState(null) // null | { room: object | null }

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const response = await fetchRooms()
      setData(response.data)
    } catch (requestError) {
      if (requestError.status === 401) {
        clearIdentity()
        navigate('/login', { replace: true })
        return
      }
      setError(requestError.status === 403 ? 'ليس لديك صلاحية لإدارة القاعات.' : requestError.message || 'تعذّر تحميل القاعات.')
    } finally {
      setLoading(false)
    }
  }, [navigate])

  useEffect(() => {
    const timer = setTimeout(load, 0)
    return () => clearTimeout(timer)
  }, [load])

  const setFilter = key => value => { setFilters(current => ({ ...current, [key]: value })); setPage(1) }
  const clearFilters = () => { setFilters({ search: '', building: '', type: '', status: '' }); setPage(1) }

  const rows = filterRooms(data.buildings, filters)
  const totalPages = Math.max(1, Math.ceil(rows.length / PER_PAGE))
  const safePage = Math.min(page, totalPages)
  const hasFilters = Boolean(filters.search || filters.building || filters.type || filters.status)
  const counts = filterRooms(data.buildings).reduce((total, room) => ({ ...total, [room.room_type]: (total[room.room_type] ?? 0) + 1 }), {})

  const columns = [
    { key: 'room', header: 'القاعة', dir: 'rtl', render: row => <div><div className="font-semibold text-[13.5px] text-text-dark">{roomLabel(row)}</div>{row.room_name && <div className="text-[12px] text-text-gray">{row.room_name}</div>}</div> },
    { key: 'building', header: 'البناء', dir: 'rtl', render: row => <div className="text-[12.5px] whitespace-nowrap"><div className="text-text-dark">{row.building_name}</div><div className="text-text-light">{row.floor_number === null ? '—' : `الطابق ${row.floor_number}`}</div></div> },
    { key: 'capacity', header: 'السعة', align: 'center', render: row => <span className="text-[12.5px] font-bold">{row.capacity ?? '—'}</span> },
    { key: 'equipment', header: 'التجهيزات', dir: 'rtl', render: row => <span className="text-[12.5px] text-text-gray">{row.equipment || '—'}</span> },
    { key: 'college', header: 'الكلية المخصصة', dir: 'rtl', render: row => <span className={`text-[12.5px] ${row.college_name ? 'font-semibold text-text-dark' : 'text-text-light'}`}>{row.college_name || 'مشتركة'}</span> },
    { key: 'days', header: 'أيام التوفر', dir: 'rtl', render: row => <span className="text-[12px] text-text-gray">{daysLabel(row.available_days)}</span> },
    { key: 'status', header: 'الحالة', dir: 'rtl', render: row => <span className={`text-[11px] font-bold px-2 py-0.5 rounded-full whitespace-nowrap ${STATUS_STYLES[row.status] ?? STATUS_STYLES.inactive}`}>{ROOM_STATUS_LABELS[row.status] ?? row.status}</span> },
    { key: 'actions', header: 'الإجراءات', dir: 'rtl', render: row => <button type="button" onClick={() => setEditor({ room: row })} className="w-8 h-8 rounded-[8px] border flex items-center justify-center text-[13px] text-blue-500 border-blue-500/20 bg-blue-50 hover:bg-blue-100 transition-colors" title="تعديل" aria-label={`تعديل ${roomLabel(row)}`}><FaPen /></button> },
  ]

  return (
    <div className="py-6 px-2" dir="rtl">
      {editor && <RoomDialog room={editor.room} data={data} onClose={() => setEditor(null)} onSaved={message => { setEditor(null); setSuccess(message); load() }} />}

      <div className="flex items-center justify-between mb-5 gap-4 flex-wrap">
        <div>
          <h2 className="text-[20px] font-black text-text-dark mb-[3px]">القاعات والمخابر</h2>
          <p className="text-[12.5px] text-text-light">
            {loading ? 'جاري التحميل…' : `${counts.amphitheater ?? 0} مدرج · ${counts.hall ?? 0} قاعة · ${counts.lab ?? 0} مخبر`}
          </p>
        </div>
        <button type="button" className={headerButton} onClick={() => setEditor({ room: null })} disabled={loading || !data.ready || !data.buildings.length}>
          <FaPlus className="text-[12px]" /> إضافة قاعة
        </button>
      </div>

      {success && <div className="mb-4"><Notice tone="success" onDismiss={() => setSuccess('')}>✓ {success}</Notice></div>}
      {!loading && !data.ready && <div className="mb-4"><Notice tone="warning">جداول القاعات لم تُضف إلى قاعدة البيانات بعد. يلزم تشغيل ملف التهيئة.</Notice></div>}
      {error && <div className="mb-4"><Notice tone="error" action={<button type="button" onClick={load} className="px-3 py-1 border border-red-300 rounded-[7px] text-[12px]">إعادة المحاولة</button>}>⚠ {error}</Notice></div>}

      <FilterBar
        search={{ value: filters.search, onChange: setFilter('search'), placeholder: 'ابحث برقم القاعة أو اسمها أو التجهيزات أو الكلية…' }}
        filters={[
          { key: 'building', value: filters.building, onChange: setFilter('building'), placeholder: 'كل الأبنية', minWidth: 190, options: data.buildings.map(building => ({ value: String(building.building_id), label: building.building_name })) },
          { key: 'type', value: filters.type, onChange: setFilter('type'), placeholder: 'كل الأنواع', options: Object.entries(ROOM_TYPE_LABELS).map(([value, label]) => ({ value, label })) },
          { key: 'status', value: filters.status, onChange: setFilter('status'), placeholder: 'كل الحالات', options: Object.entries(ROOM_STATUS_LABELS).map(([value, label]) => ({ value, label })) },
        ]}
        hasActiveFilters={hasFilters}
        onClear={clearFilters}
        disabled={loading}
      />

      <DataTable
        columns={columns}
        rows={rows.slice((safePage - 1) * PER_PAGE, safePage * PER_PAGE)}
        rowKey={row => row.room_id}
        loading={loading}
        animationKey={`${JSON.stringify(filters)}-${safePage}`}
        emptyIcon={FaDoorOpen}
        emptyTitle={error ? 'تعذّر عرض القاعات' : hasFilters ? 'لا توجد قاعات مطابقة' : 'لا توجد قاعات بعد'}
        emptySubtitle={hasFilters ? 'جرّب تعديل البحث أو الفلاتر.' : undefined}
        hasFilters={hasFilters}
        onClearFilters={clearFilters}
        page={safePage}
        totalPages={totalPages}
        onPageChange={setPage}
      />
    </div>
  )
}
