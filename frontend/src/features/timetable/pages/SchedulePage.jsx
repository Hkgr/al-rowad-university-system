import { useCallback, useEffect, useState } from 'react'
import { FaClock, FaFileExcel, FaFilePdf, FaPlus, FaTimes } from 'react-icons/fa'
import FilterBar from '../../../components/table/FilterBar'
import { exportRowsToExcel } from '../../../utils/excelExport'
import { exportRowsToPdf } from '../../../utils/pdfExport'
import { Notice, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import LectureDialog from '../components/LectureDialog'
import PeriodsDialog from '../components/PeriodsDialog'
import { cellEntries, dayLabel, exportTable, fetchOptions, fetchWeek, gridPeriods, inLevel, levelTabs, periodsFor, removeEntry, yearKey } from '../schedule'

const EMPTY_WEEK = { key: '', entries: [], offerings: [], default_periods: [], year_periods: {} }

export default function SchedulePage() {
  const [options, setOptions] = useState(null)
  const [term, setTerm] = useState({ academic_year_id: '', semester_id: '', college_id: '' })
  const [week, setWeek] = useState(EMPTY_WEEK)
  const [level, setLevel] = useState(null) // null until the director picks a year
  const [error, setError] = useState('')
  const [notices, setNotices] = useState([])
  const [slot, setSlot] = useState(null) // { day, period }
  const [periodsOpen, setPeriodsOpen] = useState(false)

  const loadOptions = useCallback(async () => {
    try {
      const { data } = await fetchOptions()
      setOptions(data)
      setTerm(current => ({
        academic_year_id: current.academic_year_id || String((data.academic_years.find(year => year.is_current) ?? data.academic_years[0])?.academic_year_id ?? ''),
        semester_id: current.semester_id || String(data.semesters[0]?.semester_id ?? ''),
        college_id: current.college_id || String(data.colleges[0]?.college_id ?? ''),
      }))
    } catch (requestError) {
      setError(requestError.status === 403 ? 'ليس لديك صلاحية لإدارة جدول الدوام.' : requestError.message || 'تعذّر تحميل البيانات.')
    }
  }, [])

  const ready = options?.ready === true
  const complete = Boolean(term.academic_year_id && term.semester_id && term.college_id)
  const termKey = `${term.academic_year_id}-${term.semester_id}-${term.college_id}`

  const loadWeek = useCallback(async () => {
    try {
      const { data } = await fetchWeek(term)
      setWeek({ key: `${term.academic_year_id}-${term.semester_id}-${term.college_id}`, ...data })
      setError('')
    } catch (requestError) {
      setError(requestError.message || 'تعذّر تحميل الجدول.')
    }
  }, [term])

  useEffect(() => {
    const timer = setTimeout(loadOptions, 0)
    return () => clearTimeout(timer)
  }, [loadOptions])

  useEffect(() => {
    if (!ready || !complete) return undefined
    const timer = setTimeout(loadWeek, 0)
    return () => clearTimeout(timer)
  }, [ready, complete, loadWeek])

  // Never show another college's lectures while the new ones load.
  const loaded = week.key === termKey
  const current = loaded ? week : EMPTY_WEEK
  const days = options?.days ?? []
  const tabs = levelTabs(current.offerings, current.entries)
  const countIn = key => current.entries.filter(entry => inLevel(entry, key)).length
  // Until a year is picked, open the first one that already has lectures.
  const activeLevel = tabs.some(tab => tab.key === level) ? level : (tabs.find(tab => countIn(tab.key) > 0) ?? tabs[0]).key
  const collegeName = options?.colleges.find(college => String(college.college_id) === term.college_id)?.college_name ?? ''
  const periods = periodsFor(current, activeLevel)
  const columns = gridPeriods(periods, current.entries, activeLevel)
  const activeTab = tabs.find(tab => tab.key === activeLevel)
  const yearLabel = activeLevel === 'other' ? 'المواد خارج الخطة' : activeTab.label

  async function remove(entry) {
    if (!window.confirm(`حذف محاضرة «${entry.course_name}» يوم ${dayLabel(entry.day_of_week)}؟`)) return
    try {
      await removeEntry(entry.timetable_entry_id)
      await loadWeek()
    } catch (requestError) {
      setError(requestError.message || 'تعذّر حذف المحاضرة.')
    }
  }

  function download(kind) {
    const { columns, rows } = exportTable({ entries: current.entries, days, periodsOf: key => periodsFor(current, key), tabs })
    const title = `جدول الدوام — ${collegeName}`
    const termLabel = [
      options.semesters.find(item => String(item.semester_id) === term.semester_id)?.semester_name,
      options.academic_years.find(item => String(item.academic_year_id) === term.academic_year_id)?.year_name,
    ].filter(Boolean).join(' ')
    if (kind === 'excel') exportRowsToExcel({ title, subtitleLines: [termLabel], sheetName: 'جدول الدوام', columns, rows, filename: `${title}.xlsx` })
    else exportRowsToPdf({ title, subtitle: termLabel, columns, rows, filename: `${title}.pdf` }).catch(() => setError('تعذّر إنشاء ملف PDF.'))
  }

  const select = key => value => setTerm(previous => ({ ...previous, [key]: value || previous[key] }))
  const canEdit = ready && complete && periods.length > 0
  const canExport = canEdit && current.entries.length > 0

  return (
    <div className="py-6 px-2" dir="rtl">
      {slot && (
        <LectureDialog
          slot={slot}
          time={columns.find(period => period.period_number === slot.period)}
          level={activeLevel}
          collegeId={term.college_id}
          offerings={current.offerings}
          rooms={options.rooms}
          faculty={options.faculty}
          onClose={() => setSlot(null)}
          onSaved={warnings => { setSlot(null); setNotices(warnings); loadWeek() }}
        />
      )}
      {periodsOpen && (
        <PeriodsDialog
          periods={periods}
          defaultPeriods={current.default_periods}
          custom={Boolean(current.year_periods?.[yearKey(activeLevel)])}
          yearLabel={yearLabel}
          collegeName={collegeName}
          scope={{ college_id: Number(term.college_id), study_year: yearKey(activeLevel) }}
          term={{ academic_year_id: Number(term.academic_year_id), semester_id: Number(term.semester_id) }}
          onClose={() => setPeriodsOpen(false)}
          onSaved={() => { setPeriodsOpen(false); loadWeek() }}
        />
      )}

      <div className="flex items-center justify-between mb-5 gap-3 flex-wrap">
        <div>
          <h2 className="text-[20px] font-black text-text-dark mb-[3px]">جدول الدوام</h2>
          <p className="text-[12.5px] text-text-light">{collegeName || 'اختر الكلية'} — {current.entries.length} محاضرة</p>
        </div>
        <div className="flex items-center gap-2 flex-wrap">
          <button type="button" className={secondaryButton} onClick={() => setPeriodsOpen(true)} disabled={!ready || !loaded}><span className="flex items-center gap-2"><FaClock /> أوقات المحاضرات</span></button>
          <button type="button" className={secondaryButton} onClick={() => download('excel')} disabled={!canExport}><span className="flex items-center gap-2"><FaFileExcel className="text-green-600" /> Excel</span></button>
          <button type="button" className={secondaryButton} onClick={() => download('pdf')} disabled={!canExport}><span className="flex items-center gap-2"><FaFilePdf className="text-red-500" /> PDF</span></button>
        </div>
      </div>

      {notices.map(message => <div key={message} className="mb-3"><Notice tone="warning" onDismiss={() => setNotices(list => list.filter(item => item !== message))}>{message}</Notice></div>)}
      {options && !options.ready && <div className="mb-4"><Notice tone="warning">جداول الدوام لم تُضف إلى قاعدة البيانات بعد. يلزم تشغيل ملف التهيئة.</Notice></div>}
      {error && <div className="mb-4"><Notice tone="error">⚠ {error}</Notice></div>}

      {ready && (
        <>
          <FilterBar
            filters={[
              { key: 'year', value: term.academic_year_id, onChange: select('academic_year_id'), placeholder: 'السنة الأكاديمية', minWidth: 150, options: options.academic_years.map(year => ({ value: String(year.academic_year_id), label: year.year_name })) },
              { key: 'semester', value: term.semester_id, onChange: select('semester_id'), placeholder: 'الفصل', minWidth: 140, options: options.semesters.map(item => ({ value: String(item.semester_id), label: item.semester_name })) },
              { key: 'college', value: term.college_id, onChange: select('college_id'), placeholder: 'الكلية', minWidth: 240, options: options.colleges.map(college => ({ value: String(college.college_id), label: college.college_name })) },
            ]}
          />

          <div className="flex gap-2 flex-wrap mb-3" role="tablist" aria-label="السنة الدراسية">
            {tabs.map(tab => (
              <button key={tab.key} type="button" role="tab" aria-selected={tab.key === activeLevel} onClick={() => setLevel(tab.key)}
                className={`px-4 py-1.5 rounded-[10px] border text-[12.5px] font-bold transition-colors ${tab.key === activeLevel ? 'bg-primary text-white border-primary' : 'bg-white text-text-dark border-primary/20 hover:bg-primary/5'}`}>
                {tab.label}{countIn(tab.key) > 0 ? ` (${countIn(tab.key)})` : ''}
              </button>
            ))}
          </div>

          {!loaded ? (
            <p className="text-[12.5px] text-text-light">جاري التحميل…</p>
          ) : columns.length === 0 ? (
            <Notice tone="info">ابدأ بتحديد «أوقات المحاضرات» (المحاضرة 1، 2…)، ثم تظهر الشبكة.</Notice>
          ) : (
            <div className="overflow-x-auto rounded-[14px] border border-primary/12 bg-white">
              <table className="w-full table-fixed border-collapse text-[12px]" style={{ minWidth: 110 + columns.length * 170 }}>
                <thead>
                  <tr className="bg-text-dark text-white">
                    <th className="w-[100px] p-3 font-bold">اليوم</th>
                    {columns.map(period => <th key={period.period_number} className="p-2 font-bold">المحاضرة {period.period_number}<span className="block text-[11px] font-normal opacity-80" dir="ltr">{period.start_time} – {period.end_time}</span></th>)}
                  </tr>
                </thead>
                <tbody>
                  {days.map(day => (
                    <tr key={day} className="border-t border-primary/10 align-top">
                      <th scope="row" className="p-3 text-[13px] font-bold text-text-dark">{dayLabel(day)}</th>
                      {columns.map(period => (
                        <td key={period.period_number} className="border-r border-primary/10 p-1.5">
                          {cellEntries(current.entries, activeLevel, day, period.period_number).map(entry => (
                            <div key={entry.timetable_entry_id} className="mb-1.5 rounded-[10px] bg-primary/[0.06] border border-primary/12 px-2 py-1.5">
                              <div className="flex items-start justify-between gap-1">
                                <span className="font-bold text-text-dark">{entry.course_name}</span>
                                <button type="button" className="text-text-light hover:text-red-500" onClick={() => remove(entry)} aria-label={`حذف ${entry.course_name}`} title="حذف"><FaTimes /></button>
                              </div>
                              <div className="text-text-gray">{[entry.teacher_name ?? 'بلا مدرس', entry.room_label.split(' — ')[0]].join(' · ')}</div>
                              {entry.start_time !== period.start_time && <div className="text-amber-700" dir="ltr">{entry.start_time} – {entry.end_time}</div>}
                              {(entry.group_label || entry.component_type === 'practical') && <div className="text-text-light">{[entry.component_type === 'practical' ? 'عملي' : null, entry.group_label].filter(Boolean).join(' · ')}</div>}
                            </div>
                          ))}
                          <button type="button" onClick={() => { setLevel(activeLevel); setSlot({ day, period: period.period_number }) }} disabled={!canEdit}
                            className="w-full rounded-[8px] border border-dashed border-primary/25 py-1 text-text-light hover:text-primary hover:border-primary disabled:opacity-40"
                            aria-label={`إضافة محاضرة يوم ${dayLabel(day)} المحاضرة ${period.period_number}`}>
                            <FaPlus className="inline text-[10px]" />
                          </button>
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </div>
  )
}
