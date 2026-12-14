import { useState } from 'react'
import { FaExclamationTriangle, FaSave, FaSpinner } from 'react-icons/fa'
import { Dialog, Field, Notice, inputClass, primaryButton, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import { COMPONENT_LABELS, addEntry, dayLabel, inLevel, roomsForDay } from '../schedule'

const KIND_LABELS = { room: 'القاعة محجوزة', teacher: 'المدرس مشغول', course: 'المادة نفسها مسجلة' }

export default function LectureDialog({ slot, time, level, collegeId, offerings, rooms, faculty, onClose, onSaved }) {
  const choices = offerings.filter(offering => inLevel(offering, level))
  const [form, setForm] = useState({ course_offering_id: '', component_type: 'theoretical', room_id: '', faculty_member_id: '', group_label: '' })
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [clash, setClash] = useState(null) // { conflicts, can_join }
  const set = (key, value) => { setForm(current => ({ ...current, [key]: value })); setClash(null); setError('') }

  const offering = choices.find(item => String(item.course_offering_id) === String(form.course_offering_id))
  const components = offering?.components ?? ['theoretical']
  const availableRooms = roomsForDay(rooms, slot.day, collegeId)

  // Picking the course or component fills in its approved teacher.
  function chooseCourse(id, component) {
    const chosen = choices.find(item => String(item.course_offering_id) === String(id))
    const nextComponent = chosen?.components.includes(component) ? component : chosen?.components[0] ?? 'theoretical'
    setForm(current => ({ ...current, course_offering_id: id, component_type: nextComponent, faculty_member_id: chosen?.teachers?.[nextComponent] ?? '' }))
    setClash(null); setError('')
  }

  async function save(joint) {
    setSaving(true); setError('')
    try {
      const response = await addEntry({
        course_offering_id: Number(form.course_offering_id),
        component_type: form.component_type,
        day_of_week: slot.day,
        period_number: slot.period,
        room_id: Number(form.room_id),
        faculty_member_id: form.faculty_member_id ? Number(form.faculty_member_id) : null,
        group_label: form.group_label.trim() || null,
        joint,
      })
      onSaved(response.data?.warnings ?? [])
    } catch (requestError) {
      if (requestError.errorCode === 'timetable_conflict') {
        setClash(requestError.details)
      } else {
        const first = Object.values(requestError.details ?? {})[0]
        setError(Array.isArray(first) ? first[0] : requestError.message || 'تعذّر حفظ المحاضرة.')
      }
    } finally {
      setSaving(false)
    }
  }

  return (
    <Dialog
      title={`إضافة محاضرة — ${dayLabel(slot.day)}، المحاضرة ${slot.period}${time ? ` (${time.start_time}–${time.end_time})` : ''}`}
      onClose={onClose}
      as="form"
      onSubmit={event => { event.preventDefault(); save(false) }}
      footer={(
        <>
          <button type="button" className={secondaryButton} onClick={onClose} disabled={saving}>إلغاء</button>
          {clash?.can_join ? (
            <button type="button" className={primaryButton} disabled={saving} onClick={() => save(true)}>تأكيد: محاضرة مشتركة</button>
          ) : (
            <button type="submit" className={primaryButton} disabled={saving || !choices.length}>
              {saving ? <FaSpinner className="animate-spin text-[11px]" /> : <FaSave className="text-[11px]" />} حفظ
            </button>
          )}
        </>
      )}
    >
      <div className="px-6 py-4 space-y-3">
        {!choices.length && <Notice tone="warning">لا توجد مواد مطروحة لهذه السنة في هذا الفصل. تُضاف المواد من بوابة العميد.</Notice>}
        <div className="grid grid-cols-2 gap-3 max-[560px]:grid-cols-1">
          <Field label="المادة *" wide>
            <select className={`${inputClass} mt-1`} value={form.course_offering_id} onChange={e => chooseCourse(e.target.value, form.component_type)} required>
              <option value="">اختر المادة</option>
              {choices.map(item => <option key={item.course_offering_id} value={item.course_offering_id}>{[item.course_code, item.course_name, item.program_name].filter(Boolean).join(' — ')}</option>)}
            </select>
          </Field>
          <Field label="المكوّن *">
            <select className={`${inputClass} mt-1`} value={form.component_type} onChange={e => chooseCourse(form.course_offering_id, e.target.value)}>
              {components.map(component => <option key={component} value={component}>{COMPONENT_LABELS[component] ?? component}</option>)}
            </select>
          </Field>
          <Field label="الفئة (اختياري)" hint="للعملي المقسوم على أكثر من مجموعة.">
            <input className={`${inputClass} mt-1`} value={form.group_label} maxLength={50} placeholder="مثال: فئة أ" onChange={e => set('group_label', e.target.value)} />
          </Field>
          <Field label="القاعة *">
            <select className={`${inputClass} mt-1`} value={form.room_id} onChange={e => set('room_id', e.target.value)} required>
              <option value="">اختر القاعة</option>
              {availableRooms.map(room => <option key={room.room_id} value={room.room_id}>{room.label}{room.capacity ? ` (${room.capacity})` : ''}</option>)}
            </select>
          </Field>
          <Field label="المدرّس">
            <select className={`${inputClass} mt-1`} value={form.faculty_member_id} onChange={e => set('faculty_member_id', e.target.value)}>
              <option value="">لم يحدد بعد</option>
              {faculty.map(member => <option key={member.faculty_member_id} value={member.faculty_member_id}>{member.name}</option>)}
            </select>
          </Field>
        </div>
        {clash && (
          <div className="rounded-[12px] border border-red-200 bg-red-50 px-4 py-3 text-[12.5px] text-red-700 space-y-1" role="alert">
            <p className="font-bold flex items-center gap-2"><FaExclamationTriangle aria-hidden="true" />{clash.can_join ? 'المدرس والقاعة نفسهما بمحاضرة أخرى بنفس الوقت' : 'يوجد تعارض'}</p>
            {clash.conflicts.map(item => (
              <p key={item.timetable_entry_id}>
                {item.kinds.map(kind => KIND_LABELS[kind]).join(' و')}: {item.course_name}{item.program_name ? ` (${item.program_name})` : ''} — {item.teacher_name ?? 'بلا مدرس'}، {item.room_label}، <span dir="ltr">{item.start_time}–{item.end_time}</span>
              </p>
            ))}
            {clash.can_join && <p>إذا كانت محاضرة واحدة تجمع المادتين أو المجموعتين فاضغط «تأكيد: محاضرة مشتركة».</p>}
          </div>
        )}
        {error && <Notice tone="error">⚠ {error}</Notice>}
      </div>
    </Dialog>
  )
}
