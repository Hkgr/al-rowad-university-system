import { useState } from 'react'
import { FaPlus, FaSave, FaSpinner, FaTimes } from 'react-icons/fa'
import { Dialog, Notice, inputClass, primaryButton, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import { savePeriods } from '../schedule'

const empty = number => ({ period_number: number, start_time: '', end_time: '' })

// Times of the numbered lectures. Nothing is preset: the director enters them.
export default function PeriodsDialog({ periods, onClose, onSaved }) {
  const [rows, setRows] = useState(() => (periods.length ? periods : [1, 2, 3, 4].map(empty)))
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const set = (index, key, value) => setRows(current => current.map((row, i) => (i === index ? { ...row, [key]: value } : row)))

  async function submit(event) {
    event.preventDefault()
    setSaving(true); setError('')
    try {
      await savePeriods(rows)
      onSaved()
    } catch (requestError) {
      const first = Object.values(requestError.details ?? {})[0]
      setError(Array.isArray(first) ? first[0] : requestError.message || 'تعذّر حفظ الأوقات.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <Dialog
      title="أوقات المحاضرات"
      maxWidth="max-w-[480px]"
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
        {rows.map((row, index) => (
          <div key={row.period_number} className="grid grid-cols-[90px_1fr_1fr_32px] items-center gap-2 text-[12.5px]">
            <span className="font-bold text-text-dark">المحاضرة {row.period_number}</span>
            <label>من<input type="time" required className={`${inputClass} mt-1`} value={row.start_time} onChange={e => set(index, 'start_time', e.target.value)} /></label>
            <label>إلى<input type="time" required className={`${inputClass} mt-1`} value={row.end_time} onChange={e => set(index, 'end_time', e.target.value)} /></label>
            {index === rows.length - 1 && rows.length > 1 ? (
              <button type="button" aria-label={`حذف المحاضرة ${row.period_number}`} title="حذف" className="mt-5 text-red-500" onClick={() => setRows(current => current.slice(0, -1))}><FaTimes /></button>
            ) : <span />}
          </div>
        ))}
        {rows.length < 12 && (
          <button type="button" className="flex items-center gap-2 text-[12.5px] font-bold text-primary-dark" onClick={() => setRows(current => [...current, empty(current.length + 1)])}>
            <FaPlus className="text-[11px]" /> إضافة محاضرة
          </button>
        )}
        {error && <Notice tone="error">⚠ {error}</Notice>}
      </div>
    </Dialog>
  )
}
