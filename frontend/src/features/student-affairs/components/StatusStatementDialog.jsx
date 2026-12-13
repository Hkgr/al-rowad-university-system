import { useEffect, useRef, useState } from 'react'
import { useBlocker } from 'react-router-dom'
import { getIdentity } from '../../auth/auth'
import { Dialog, Field, Notice, inputClass, primaryButton, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import { canExtractStatusStatement, exportStatement, readStatement, statementFields } from '../lib/statusStatement'

export default function StatusStatementDialog({ studentId, onClose }) {
  const identity = JSON.stringify(getIdentity())
  const [context, setContext] = useState(null)
  const [fields, setFields] = useState(null)
  const [error, setError] = useState('')
  const [errors, setErrors] = useState({})
  const [busy, setBusy] = useState(false)
  const [retry, setRetry] = useState(0)
  const container = useRef(null), pending = useRef(false), exportAbort = useRef(null), alive = useRef(true), closeRef = useRef(null)
  const validIdentity = () => alive.current && JSON.stringify(getIdentity()) === identity && canExtractStatusStatement()
  const dirty = fields && context && JSON.stringify(fields) !== JSON.stringify(context.fields)
  const blocker = useBlocker(({ currentLocation, nextLocation }) => (dirty || pending.current) && (currentLocation.pathname !== nextLocation.pathname || currentLocation.search !== nextLocation.search))
  const close = () => { if (!pending.current && (!dirty || window.confirm('إلغاء التعديلات الخاصة بالإفادة؟ لن تتغير بيانات الطالب.'))) onClose() }
  useEffect(() => { closeRef.current = close })
  useEffect(() => {
    alive.current = true
    return () => { alive.current = false; exportAbort.current?.abort() }
  }, [])
  useEffect(() => {
    const abort = new AbortController()
    let active = true
    readStatement(studentId, abort.signal).then(data => {
      if (active && JSON.stringify(getIdentity()) === identity) { setContext(data); setFields(data.fields); setError('') }
    }).catch(e => {
      if (active && e.name !== 'AbortError') {
        if ([401, 403].includes(e.status)) { onClose(); return }
        setError(e.message || 'تعذرت قراءة بيانات الإفادة.')
      }
    })
    return () => { active = false; abort.abort() }
  }, [studentId, identity, retry, onClose])
  useEffect(() => {
    const dialog = container.current?.closest?.('[role="dialog"]')
    if (!dialog) return
    const previous = document.activeElement
    dialog.setAttribute('aria-modal', 'true')
    const focusable = () => [...dialog.querySelectorAll('button:not(:disabled), input:not(:disabled)')]
    focusable()[0]?.focus()
    const keydown = e => {
      if (e.key === 'Escape') { e.preventDefault(); closeRef.current?.() }
      if (e.key === 'Tab') {
        const nodes = focusable(), first = nodes[0], last = nodes.at(-1)
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last?.focus() }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first?.focus() }
      }
    }
    dialog.addEventListener('keydown', keydown)
    return () => { dialog.removeEventListener('keydown', keydown); previous?.focus?.() }
  }, [])
  useEffect(() => {
    if (!dirty && !busy) return
    const leave = e => { e.preventDefault(); e.returnValue = '' }
    window.addEventListener('beforeunload', leave)
    return () => window.removeEventListener('beforeunload', leave)
  }, [dirty, busy])
  async function generate(e) {
    e.preventDefault()
    if (pending.current || !fields || !validIdentity()) return
    pending.current = true; setBusy(true); setError(''); setErrors({})
    exportAbort.current = new AbortController()
    try {
      const file = await exportStatement(studentId, { ...fields }, exportAbort.current.signal)
      if (!validIdentity()) return
      const url = URL.createObjectURL(file.blob), link = document.createElement('a')
      link.href = url; link.download = file.filename; document.body.appendChild(link); link.click(); link.remove()
      setTimeout(() => URL.revokeObjectURL(url), 1000)
    } catch (e) {
      if (!validIdentity() || e.name === 'AbortError') return
      if ([401, 403].includes(e.status)) { onClose(); return }
      setError(e.status === 422 ? 'راجع الحقول المحددة؛ بقيت تعديلات الإفادة كما أدخلتها.' : e.message)
      setErrors(e.details || {})
    } finally { pending.current = false; if (alive.current) setBusy(false) }
  }
  if (!canExtractStatusStatement()) return null
  return <Dialog title="استخراج بيان وضع" onClose={close}>
    <form ref={container} onSubmit={generate} className="space-y-4 p-5" dir="rtl">
      <Notice>التعديلات تخص هذه الإفادة فقط، ولا تُحفظ في سجل الطالب. راجع البيانات ورقم الإفادة قبل الاستخراج.</Notice>
      {error && <Notice tone="error">{error}</Notice>}
      {!fields ? <><p role="status" className="text-[13px]">{error ? 'تعذر تحميل البيانات.' : 'تحميل بيانات الطالب…'}</p>{error && <button type="button" className={secondaryButton} onClick={() => { setError(''); setRetry(v => v + 1) }}>إعادة المحاولة</button>}</>
        : <div className="grid grid-cols-2 gap-4 max-[560px]:grid-cols-1">{statementFields.map(([key, label]) => <Field key={key} label={label} hint={context.hints?.[key] || (!fields[key] ? 'غير مسجل؛ يمكن استكماله يدويًا أو تركه فارغًا إن لم ينطبق.' : '')} error={errors[key]?.[0]}>
          <input className={inputClass} type={key === 'issue_date' ? 'date' : 'text'} value={fields[key]} disabled={busy}
            required={['first_name', 'last_name', 'issue_number', 'issue_date'].includes(key)} maxLength={key === 'birth_place' ? 255 : (['college', 'department'].includes(key) ? 180 : 100)}
            onChange={e => setFields(current => ({ ...current, [key]: e.target.value }))} />
        </Field>)}</div>}
      <div className="flex flex-wrap gap-3"><button type="submit" className={primaryButton} disabled={!fields || busy}>{busy ? 'جارٍ استخراج الملف…' : 'استخراج PDF'}</button><button type="button" className={secondaryButton} disabled={busy} onClick={close}>إلغاء</button></div>
      {blocker.state === 'blocked' && <Notice tone="warning">هناك تعديلات تخص الإفادة. <button type="button" onClick={() => blocker.reset()}>البقاء</button>{!busy && <button type="button" onClick={() => blocker.proceed()}>تجاهلها والمتابعة</button>}</Notice>}
    </form>
  </Dialog>
}
