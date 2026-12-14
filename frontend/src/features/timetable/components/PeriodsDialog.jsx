import { useState } from 'react'
import { FaPlus, FaSave, FaSpinner, FaTimes } from 'react-icons/fa'
import { Dialog, Notice, inputClass, primaryButton, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import { savePeriods } from '../schedule'

const empty = number => ({ period_number: number, start_time: '', end_time: '' })

// Times of the numbered lectures, for one study year of a college or as the default
// of those without their own. Nothing is preset: the director enters them.
export default function PeriodsDialog({ periods, defaultPeriods, custom, yearLabel, collegeName, scope: year, term, onClose, onSaved }) {
  const startRows = list => (list.length ? list : [1, 2, 3, 4].map(empty))
  // The first setup is normally the default; after that, changes are for one year.
  const [scope, setScope] = useState(() => (custom || defaultPeriods.length ? 'year' : 'all'))
  const [rows, setRows] = useState(() => startRows(scope === 'year' ? periods : defaultPeriods))
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const set = (index, key, value) => setRows(current => current.map((row, i) => (i === index ? { ...row, [key]: value } : row)))

  function chooseScope(next) {
    setScope(next)
    setRows(startRows(next === 'year' ? periods : defaultPeriods))
    setError('')
  }

  async function save(list) {
    setSaving(true); setError('')
    try {
      await savePeriods({ ...term, ...(scope === 'year' ? year : {}), periods: list })
      onSaved()
    } catch (requestError) {
      const first = Object.values(requestError.details ?? {})[0]
      setError(Array.isArray(first) ? first[0] : requestError.message || 'تعذّر حفظ الأوقات.')
    } finally {
      setSaving(false)
    }
  }

  const submit = event => { event.preventDefault(); save(rows) }
  const choice = (value, title, hint) => (
    <label className={`flex items-start gap-2 rounded-[10px] border px-3 py-2 cursor-pointer ${scope === value ? 'border-primary bg-primary/[0.05]' : 'border-primary/15'}`}>
      <input type="radio" name="periods-scope" className="mt-1" checked={scope === value} onChange={() => chooseScope(value)} />
      <span><span className="block font-bold text-text-dark">{title}</span><span className="block text-[11.5px] text-text-light">{hint}</span></span>
    </label>
  )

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
        <fieldset className="space-y-2 text-[12.5px]">
          <legend className="sr-only">لمن هذه الأوقات</legend>
          {choice('year', `${yearLabel} فقط`, `${collegeName} — ${custom ? 'لها أوقات خاصة' : 'تتبع الأوقات العامة حاليًا'}`)}
          {choice('all', 'الأوقات العامة', 'لكل الكليات والسنوات التي ليس لها أوقات خاصة.')}
        </fieldset>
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
        {custom && scope === 'year' && defaultPeriods.length > 0 && (
          <button type="button" className="block text-[12.5px] font-bold text-text-light underline" disabled={saving} onClick={() => save([])}>
            الرجوع إلى الأوقات العامة
          </button>
        )}
        {error && <Notice tone="error">⚠ {error}</Notice>}
      </div>
    </Dialog>
  )
}
