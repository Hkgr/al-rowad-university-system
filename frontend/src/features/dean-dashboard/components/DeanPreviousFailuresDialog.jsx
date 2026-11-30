import { useEffect } from 'react'
import { FaTimes } from 'react-icons/fa'
import { STUDENT_STATUS_BY_CODE } from '../utils/studentDisplay'

const RESULT_LABELS = {
  failed: 'راسب',
  deprived: 'محروم',
}

// Read-only list of students who failed a course before and have not passed
// it since. Same shell as DeanConfirmDialog, with a single close action.
export default function DeanPreviousFailuresDialog({ course, failures, onClose }) {
  useEffect(() => {
    function onKey(event) {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  const students = failures?.students ?? []

  return (
    <div
      className="fixed inset-0 z-[80] flex items-end sm:items-center justify-center bg-black/45 p-0 sm:p-4"
      dir="rtl"
      role="dialog"
      aria-modal="true"
      aria-labelledby="dean-previous-failures-title"
      onClick={event => {
        if (event.target === event.currentTarget) onClose()
      }}
    >
      <div className="w-full sm:max-w-[640px] max-h-[96vh] overflow-y-auto bg-white rounded-t-[18px] sm:rounded-[18px] shadow-2xl">
        <div className="flex items-center justify-between border-b border-primary/10 px-5 py-4 sticky top-0 bg-white z-10">
          <div className="min-w-0">
            <h3 id="dean-previous-failures-title" className="text-[16px] font-black text-text-dark">
              الراسبون سابقاً في المادة
            </h3>
            <p className="mt-0.5 text-[12px] text-text-light">
              {course?.course_code ? `${course.course_code} — ` : ''}{course?.course_name ?? ''}
            </p>
          </div>
          <button
            type="button"
            className="p-2 text-text-light hover:text-text-dark"
            onClick={onClose}
            aria-label="إغلاق"
            title="إغلاق"
          >
            <FaTimes aria-hidden="true" />
          </button>
        </div>

        <div className="px-5 py-4 space-y-3">
          <p className="text-[12px] text-text-light">
            طلاب البرنامج الذين رسبوا أو حُرموا في هذه المادة بنتيجة معتمدة ولم ينجحوا فيها بعد، بمن فيهم المجمّدون والموقوفون. لا تشمل القائمة الخريجين والمنسحبين.
          </p>

          {students.length === 0 ? (
            <p className="text-[13px] text-text-light py-5 text-center">لا يوجد طلاب راسبون سابقاً في هذه المادة.</p>
          ) : (
            <div className="space-y-2">
              {students.map(student => {
                const status = STUDENT_STATUS_BY_CODE[student.student_status_code]
                return (
                  <div
                    key={student.student_id}
                    className="border border-primary/12 rounded-[14px] bg-white px-3.5 py-3 flex items-start justify-between gap-3"
                  >
                    <div className="min-w-0">
                      <p className="font-mono text-[12.5px] font-black text-primary-dark">{student.student_number || '—'}</p>
                      <p className="text-[13.5px] font-extrabold text-text-dark break-words">{student.full_name || '—'}</p>
                      <p className="text-[11.5px] text-text-light mt-1">
                        آخر نتيجة: {RESULT_LABELS[student.last_result_status] ?? '—'}
                        {student.last_semester || student.last_academic_year
                          ? ` — ${[student.last_semester, student.last_academic_year].filter(Boolean).join(' ')}`
                          : ''}
                        {student.failed_attempts_count > 1 ? ` · عدد المحاولات غير الناجحة: ${student.failed_attempts_count}` : ''}
                      </p>
                    </div>
                    {status ? (
                      <span
                        className="shrink-0 inline-block px-2 py-0.5 rounded-full text-[10.5px] font-bold whitespace-nowrap"
                        style={{ color: status.color, background: status.bg }}
                      >
                        {status.ar}
                      </span>
                    ) : null}
                  </div>
                )
              })}
            </div>
          )}
        </div>

        <div className="flex items-center justify-end gap-2 px-5 py-4 border-t border-primary/10">
          <button
            type="button"
            className="px-4 py-2 border border-primary/20 rounded-[10px] text-[13px] font-bold text-text-gray hover:bg-primary/5"
            onClick={onClose}
          >
            إغلاق
          </button>
        </div>
      </div>
    </div>
  )
}
