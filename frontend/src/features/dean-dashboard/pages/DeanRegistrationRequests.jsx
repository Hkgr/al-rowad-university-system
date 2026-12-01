import { useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { FaCheckCircle, FaClock } from 'react-icons/fa'
import DataTable from '../../../components/table/DataTable'
import FilterBar from '../../../components/table/FilterBar'
import { apiRequest } from '../../../services/apiClient'
import { formatUniversityDateTime, registrationPhaseLabel } from '../../registration-requests/registrationDeadlinePresentation'
import {
  STATUS_LABELS,
  STATUS_TONES,
  decisionDeadline,
  matchesStudent,
  requestHours,
  sharedTerm,
} from '../utils/registrationQueue'

const PER_PAGE = 50

const KINDS = [
  { key: 'initial', label: 'طلبات التسجيل', resource: 'registration-requests', idKey: 'student_registration_request_id', path: '/dean/registration-requests' },
  { key: 'modification', label: 'طلبات تعديل التسجيل', resource: 'registration-modifications', idKey: 'student_registration_modification_request_id', path: '/dean/registration-modifications' },
  { key: 'replacement', label: 'طلبات استبدال المقررات الملغاة', resource: 'registration-replacements', idKey: 'student_registration_replacement_request_id', path: '/dean/registration-replacements' },
]

const STATUS_FILTERS = [
  { key: 'submitted', label: 'بانتظار المراجعة' },
  { key: 'returned', label: 'المعادة للتعديل' },
  { key: 'approved', label: 'المعتمدة' },
  { key: 'expired', label: 'انتهت دون اعتماد' },
]

const EMPTY = {
  submitted: ['لا توجد طلبات بانتظار مراجعتك', 'تمت مراجعة كل الطلبات المرسلة في هذا القسم.'],
  returned: ['لا توجد طلبات معادة للتعديل', null],
  approved: ['لا توجد طلبات معتمدة بعد', null],
  expired: ['لا توجد طلبات انتهت مهلتها', null],
}

function formatDateTime(value) {
  if (!value) return '—'
  return String(value).replace('T', ' ').slice(0, 16)
}

export default function DeanRegistrationRequests() {
  const navigate = useNavigate()
  const [kind, setKind] = useState('initial')
  const [status, setStatus] = useState('submitted')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [summaries, setSummaries] = useState({})
  const [search, setSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const config = KINDS.find(item => item.key === kind) ?? KINDS[0]
  const requestKey = `${kind}:${status}:${page}`

  useEffect(() => {
    let active = true

    async function load() {
      setLoading(true)
      setError('')
      try {
        const resource = config.resource
        const response = await apiRequest(`/v1/academic-advising/${resource}?status=${status}&page=${page}&per_page=${PER_PAGE}`)
        if (!active) return
        const data = response?.data ?? {}
        setResult({ key: requestKey, kind, data })
        if (data.summary) setSummaries(current => ({ ...current, [kind]: data.summary }))
      } catch (requestError) {
        if (!active) return
        if (requestError.status === 401) {
          navigate('/login', { replace: true })
          return
        }
        setError(requestError.status === 403
          ? 'ليس لديك صلاحية لعرض طلبات التسجيل.'
          : (requestError.message || 'تعذّر تحميل الطلبات.'))
      } finally {
        if (active) setLoading(false)
      }
    }

    load()
    return () => { active = false }
  }, [config.resource, kind, navigate, page, requestKey, status])

  // Pending counts for the other tabs, so the dean sees where work is waiting
  // without opening each one. Best effort: a failure only hides the badge.
  useEffect(() => {
    let active = true
    KINDS.filter(item => item.key !== 'initial').forEach(item => {
      apiRequest(`/v1/academic-advising/${item.resource}?status=submitted&per_page=1`)
        .then(response => {
          if (active && response?.data?.summary) setSummaries(current => ({ ...current, [item.key]: current[item.key] ?? response.data.summary }))
        })
        .catch(() => {})
    })
    return () => { active = false }
  }, [])

  // Rows from the last completed load stay on screen (dimmed) while the next
  // one loads, so switching tabs never blanks the page.
  const shownKind = result?.kind ?? kind
  const shownConfig = KINDS.find(item => item.key === shownKind) ?? KINDS[0]
  const refreshing = loading && Boolean(result) && result.key !== requestKey
  const allRows = useMemo(() => result?.data?.requests ?? [], [result])
  const rows = useMemo(() => allRows.filter(row => matchesStudent(row, search)), [allRows, search])
  const meta = result?.data?.meta ?? null
  const totalPages = Math.max(1, Number(meta?.last_page) || 1)
  const term = useMemo(() => sharedTerm(allRows), [allRows])
  const summary = summaries[kind] ?? { submitted: 0, returned: 0, approved: 0, expired: 0 }

  function chooseKind(next) {
    if (next === kind) return
    setKind(next)
    setStatus('submitted')
    setPage(1)
  }

  function chooseStatus(next) {
    if (next === status) return
    setStatus(next)
    setPage(1)
  }

  const columns = [
    {
      key: 'student',
      header: 'الطالب',
      render: row => (
        <div className="min-w-[180px]">
          <p className="font-bold text-text-dark text-[13.5px]">{row.student?.full_name || '—'}</p>
          <p className="mt-0.5 text-[12px] text-text-light">
            <span className="font-mono">{row.student?.student_number || '—'}</span>
            {row.student?.program?.program_name ? ` · ${row.student.program.program_name}` : ''}
          </p>
        </div>
      ),
    },
    ...(term ? [] : [{
      key: 'term',
      header: 'الفصل',
      render: row => (
        <div className="text-[12.5px]">
          <p className="font-semibold text-text-dark">{row.semester?.semester_name || '—'} {row.academic_year?.year_name || ''}</p>
          <p className="text-text-light">{registrationPhaseLabel(row.registration_calendar)}</p>
        </div>
      ),
    }]),
    {
      key: 'hours',
      header: shownKind === 'replacement' ? 'البدائل' : 'الساعات',
      render: row => {
        const hours = requestHours(shownKind, row)
        return (
          <div className="min-w-[120px] text-[12.5px]">
            <p className="font-bold text-text-dark tabular-nums">{hours.main} <span className="font-medium text-text-light">{hours.unit}</span></p>
            {hours.max !== null && hours.projected !== null ? (
              <>
                <div className="mt-1 h-1.5 w-full max-w-[120px] overflow-hidden rounded-full bg-primary/10" aria-hidden="true">
                  <div className={`h-full rounded-full ${hours.over ? 'bg-red-500' : 'bg-primary'}`} style={{ width: `${Math.round((hours.ratio ?? 0) * 100)}%` }} />
                </div>
                <p className={`mt-0.5 tabular-nums ${hours.over ? 'font-bold text-red-700' : 'text-text-light'}`}>
                  الإجمالي {hours.projected} من {hours.max}
                </p>
              </>
            ) : null}
          </div>
        )
      },
    },
    {
      key: 'submitted_at',
      header: 'أُرسل',
      render: row => (
        <div className="text-[12.5px] whitespace-nowrap">
          <p className="text-text-dark tabular-nums" dir="ltr">{formatDateTime(row.last_submitted_at)}</p>
          {Number(row.submission_version) > 1 ? (
            <p className="text-text-light">إعادة إرسال (المرة {row.submission_version})</p>
          ) : null}
        </div>
      ),
    },
    ...(status === 'submitted' ? [{
      key: 'deadline',
      header: 'مهلة القرار',
      render: row => {
        const deadline = decisionDeadline(row)
        if (deadline.urgent) {
          return (
            <span className="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11.5px] font-bold text-amber-800 whitespace-nowrap">
              <FaClock className="text-[10px]" aria-hidden="true" />
              تنتهي خلال {deadline.hoursLeft} ساعة
            </span>
          )
        }
        if (deadline.endsAt && !deadline.open) return <span className="text-[12px] font-semibold text-red-700">انتهت مهلة القرار</span>
        return term ? <span className="text-[12px] text-text-light">ضمن المهلة</span> : <span className="text-[12px] text-text-light">{formatUniversityDateTime(row.registration_calendar?.advisor_approval_ends_at)}</span>
      },
    }] : []),
    {
      key: 'status',
      header: 'الحالة',
      render: row => (
        <span className={`inline-block rounded-full border px-2 py-0.5 text-[11.5px] font-bold whitespace-nowrap ${STATUS_TONES[row.status] ?? STATUS_TONES.draft}`}>
          {STATUS_LABELS[row.status] || row.status}
        </span>
      ),
    },
    {
      key: 'open',
      header: '',
      align: 'left',
      render: row => {
        const review = row.status === 'submitted' && decisionDeadline(row).open
        return (
          <button
            type="button"
            className={`rounded-[10px] px-3.5 py-1.5 text-[12.5px] font-bold transition-colors duration-150 whitespace-nowrap ${
              review ? 'bg-primary text-white hover:bg-primary-dark' : 'border border-primary/20 text-primary-dark hover:bg-primary/5'
            }`}
            onClick={() => navigate(`${shownConfig.path}/${row[shownConfig.idKey]}`)}
          >
            {review ? 'مراجعة' : 'عرض'}
          </button>
        )
      },
    },
  ]

  function cell(key, row) {
    const column = columns.find(item => item.key === key)
    return column ? column.render(row) : null
  }

  function changePage(next) {
    setPage(Math.min(Math.max(1, next), totalPages))
  }

  const [emptyTitle, emptySubtitle] = search.trim()
    ? ['لا يوجد طالب مطابق للبحث', totalPages > 1 ? 'البحث يشمل الطلبات المعروضة في هذه الصفحة فقط.' : null]
    : (EMPTY[status] ?? ['لا توجد طلبات في هذه الحالة.', null])

  return (
    <div className="space-y-5" dir="rtl">
      <header className="bg-white border border-primary/12 rounded-[18px] px-6 py-5">
        <h1 className="text-[22px] font-black text-text-dark">طلبات تسجيل الطلاب</h1>
        <p className="mt-2 text-[13.5px] text-text-light leading-7">
          راجع طلبات طلاب الكلية واعتمدها أو أعدها مع سبب. الاعتماد يثبّت تسجيل الطالب نهائياً.
        </p>
      </header>

      <div className="flex flex-wrap gap-1.5 rounded-[14px] border border-primary/12 bg-white p-1.5" role="tablist" aria-label="نوع الطلب">
        {KINDS.map(item => {
          const selected = kind === item.key
          const pending = summaries[item.key]?.submitted ?? 0
          return (
            <button
              key={item.key}
              type="button"
              role="tab"
              aria-selected={selected}
              onClick={() => chooseKind(item.key)}
              className={`inline-flex items-center gap-2 rounded-[10px] px-4 py-2 text-[13px] font-bold transition-colors duration-200 ${
                selected ? 'bg-primary text-white shadow-[0_2px_8px_rgba(26,46,16,0.15)]' : 'text-primary-dark hover:bg-primary/[0.06]'
              }`}
            >
              {item.label}
              {pending > 0 ? (
                <span className={`min-w-[22px] rounded-full px-1.5 py-0.5 text-center text-[11px] font-black tabular-nums ${selected ? 'bg-white text-primary-dark' : 'bg-amber-500 text-white'}`}>
                  {pending}
                </span>
              ) : null}
            </button>
          )
        })}
      </div>

      <div className="grid grid-cols-4 max-[1000px]:grid-cols-2 gap-3">
        {STATUS_FILTERS.map(card => {
          const selected = status === card.key
          return (
            <button
              key={card.key}
              type="button"
              aria-pressed={selected}
              onClick={() => chooseStatus(card.key)}
              className={`text-right rounded-[16px] border px-4 py-3.5 transition-all duration-200 ${
                selected ? 'border-primary bg-primary/[0.07] shadow-[0_2px_12px_rgba(26,46,16,0.08)]' : 'border-primary/12 bg-white hover:border-primary/30'
              }`}
            >
              <p className="text-[12px] font-semibold text-text-light">{card.label}</p>
              <p className={`mt-0.5 text-[24px] font-black tabular-nums ${card.key === 'submitted' && summary.submitted > 0 ? 'text-primary-dark' : 'text-text-dark'}`}>
                {summary[card.key] ?? 0}
              </p>
            </button>
          )
        })}
      </div>

      {error ? (
        <p className="px-4 py-2.5 text-[12.5px] text-red-600 bg-red-50 border border-red-200 rounded-[10px]">⚠ {error}</p>
      ) : null}

      {term && rows.length > 0 ? (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-[12px] border border-primary/12 bg-primary/[0.03] px-4 py-2.5 text-[12.5px] text-text-dark">
          <span className="font-bold">{term.semesterName} {term.yearName}</span>
          <span className="text-text-light">{registrationPhaseLabel(term.calendar)}</span>
          {term.calendar?.advisor_approval_ends_at ? (
            <span>آخر موعد لقرار المرشد: <b>{formatUniversityDateTime(term.calendar.advisor_approval_ends_at)}</b></span>
          ) : null}
        </div>
      ) : null}

      <FilterBar
        search={{
          value: search,
          onChange: setSearch,
          placeholder: 'بحث برقم الطالب أو اسمه أو برنامجه',
        }}
        filters={[]}
      />
      {totalPages > 1 && search.trim() ? (
        <p className="-mt-3 text-[12px] text-text-light">البحث يشمل الطلبات المعروضة في هذه الصفحة فقط.</p>
      ) : null}

      <div className="relative">
        <div className={`absolute inset-x-0 -top-2 h-0.5 overflow-hidden rounded-full transition-opacity duration-200 ${refreshing ? 'opacity-100' : 'opacity-0'}`} aria-hidden="true">
          <div className="h-full w-1/3 animate-[pulse_1s_ease-in-out_infinite] bg-primary" />
        </div>
        <div className={`transition-opacity duration-200 ${refreshing ? 'opacity-55 pointer-events-none' : 'opacity-100'}`} aria-busy={loading}>
          <div className="hidden md:block">
          <DataTable
            columns={columns}
            rows={rows}
            rowKey={row => row[shownConfig.idKey]}
            loading={loading && !result}
            animationKey={result?.key}
            emptyIcon={status === 'submitted' && !search.trim() ? FaCheckCircle : undefined}
            emptyTitle={emptyTitle}
            emptySubtitle={emptySubtitle ?? undefined}
            page={page}
            totalPages={totalPages}
            onPageChange={changePage}
          />
          </div>

          <div className="md:hidden">
            {loading && !result ? (
              <p className="py-12 text-center text-[13.5px] text-text-light">جاري التحميل…</p>
            ) : rows.length === 0 ? (
              <div className="rounded-[16px] border border-primary/12 bg-white px-4 py-10 text-center">
                <p className="text-[15px] font-bold text-text-gray">{emptyTitle}</p>
                {emptySubtitle ? <p className="mt-1 text-[12.5px] text-text-light">{emptySubtitle}</p> : null}
              </div>
            ) : (
              <ul className="space-y-3">
                {rows.map(row => (
                  <li key={row[shownConfig.idKey]} className="rounded-[16px] border border-primary/12 bg-white px-4 py-3.5 shadow-[0_1px_8px_rgba(26,46,16,0.04)]">
                    <div className="flex items-start justify-between gap-3">
                      {cell('student', row)}
                      {cell('status', row)}
                    </div>
                    <div className="mt-3 grid grid-cols-2 gap-3">
                      {cell('hours', row)}
                      {cell('submitted_at', row)}
                    </div>
                    {status === 'submitted' ? <div className="mt-2">{cell('deadline', row)}</div> : null}
                    {!term ? <div className="mt-2">{cell('term', row)}</div> : null}
                    <div className="mt-3 flex justify-end">{cell('open', row)}</div>
                  </li>
                ))}
              </ul>
            )}
            {totalPages > 1 ? (
              <div className="mt-4 flex items-center justify-center gap-3 text-[13px]">
                <button type="button" className="rounded-[10px] border border-primary/20 bg-white px-4 py-2 font-semibold text-primary-dark disabled:opacity-40" disabled={page <= 1} onClick={() => changePage(page - 1)}>السابق</button>
                <span className="text-text-gray"><b className="text-primary">{page}</b> من {totalPages}</span>
                <button type="button" className="rounded-[10px] border border-primary/20 bg-white px-4 py-2 font-semibold text-primary-dark disabled:opacity-40" disabled={page >= totalPages} onClick={() => changePage(page + 1)}>التالي</button>
              </div>
            ) : null}
          </div>
        </div>
      </div>
    </div>
  )
}
