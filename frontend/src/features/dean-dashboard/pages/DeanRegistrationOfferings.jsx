import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { FaCheck, FaPaperPlane, FaPlus, FaSpinner, FaTimes } from 'react-icons/fa'
import { apiRequest } from '../../../services/apiClient'
import { hasPermission, PERMISSIONS } from '../../auth/auth'
import DeanConfirmDialog from '../components/DeanConfirmDialog'
import DeanTimetableDialog from '../components/DeanTimetableDialog'
import DeanPreviousFailuresDialog from '../components/DeanPreviousFailuresDialog'
import TeacherAssignmentManagerModal from '../components/TeacherAssignmentManagerModal'
import OfficialTimetable from '../../registration-requests/OfficialTimetable'
import { calendarApi } from '../../academic-calendar/academicCalendarApi'
import {
  ROW_GROUPS,
  ROW_TONES,
  buildSendPlan,
  groupCounts,
  offeringRowState,
  progressSteps,
  registrationWindowFor,
  shortDate,
  suggestedSemesterId,
} from '../utils/deanOfferingRowState'
import { firstApiErrorMessage, offeringStatusLabel, displayValue } from '../utils/teacherDisplay'
import CourseRequirementBadges from '../../../components/academic/CourseRequirementBadges'
import {
  instructorCoverageComplete,
  instructorCoverageSummary,
  instructorRoleTeacherName,
} from '../utils/courseOfferingDisplay'
import {
  requestStatusLabel,
  reviewStatusLabel,
} from '../../vice-presidency/utils/exceptionalOpeningLabels'
import {
  ADVISORY_NOTICE,
  CLEAR_DRAFT_WARNING,
  CLOSURE_REQUEST_SUBMITTED,
  CLOSURE_REQUEST_WARNING,
  advisoryLevelLabel,
  advisorySemesterDiffers,
  advisorySemesterLabel,
  actualTermPreparationRows,
  applyAdvisoryPlan,
  BULK_PREPARE_REFRESH_WARNING,
  canSubmitCurrentWorkflowRequest,
  catalogCoursesForAdvisoryLevel,
  currentWorkflowRequest,
  matchesCourseSearch,
  openOfferingIds,
  pagedResourceRows,
  recommendedSemesterMatches,
  executeBulkPreparationPhases,
  existingGovernanceMinimums,
  governancePreparationIds,
  governanceProposalEditable,
  canRemoveFromPreparation,
  isRemovedFromPreparation,
  governanceSavePreview,
  governanceStatusLabel,
  isRegularMandatoryCourse,
  requiresSemesterOfferingMinimum,
  uniqueProgramCourseIds,
} from '../utils/deanOfferingPlanner'

// The one governed path for semester offerings, in the order the server enforces it.
const DEAN_OFFERING_STEPS = [
  {
    title: 'اختيار المواد',
    text: 'في الفصلين الأول والثاني تدخل كل المواد الإجبارية تلقائيًا. أضف الاختيارية بـ«إضافة مادة» أو «إضافة الخطة الإرشادية»، ثم احفظ. في الفصل الصيفي تحدد كل مادة بنفسك.',
  },
  {
    title: 'تكليف المدرسين',
    text: 'اضغط «كلّف مدرسًا» في صف المادة واقترح مدرسًا لكل جزء تتطلبه (نظري أو عملي). يصبح التكليف نافذًا بعد موافقة النائب العلمي.',
  },
  {
    title: 'الإرسال للاعتماد العلمي',
    text: 'يكفي أن يكون المدرس مقترحًا؛ يعتمد النائب العلمي التكليف أولًا ثم الطرح. المادة الإجبارية بلا مدرس تُرسل كطلب فتح استثنائي يحتاج موافقة النائبين العلمي والإداري، والاختيارية بلا مدرس لا تُرسل.',
  },
  {
    title: 'الاعتماد والفتح',
    text: 'عند الاعتماد تُفتح المادة للتسجيل تلقائيًا. إذا أُعيدت يظهر سبب الإعادة في صفها؛ عدّلها ثم اضغط «تصحيح وإعادة الإرسال».',
  },
  {
    title: 'تسجيل الطلاب',
    text: 'يسجّل الطلاب خلال موعد «تسجيل المقررات» المنشور في التقويم الأكاديمي فقط، وتتابع طلباتهم من «طلبات تسجيل الطلاب».',
  },
]

const ROW_ACTION_LABELS = {
  assign: 'كلّف مدرسًا',
  submit: 'أرسل للاعتماد',
  resubmit: 'تصحيح وإعادة الإرسال',
  view: 'عرض',
}

const SELECTION_STORAGE_KEY = 'dean.registrationOfferings.selection'

function readStoredSelection() {
  try {
    return JSON.parse(window.localStorage.getItem(SELECTION_STORAGE_KEY) || 'null')
  } catch {
    return null
  }
}

function storeSelection(selection) {
  try {
    window.localStorage.setItem(SELECTION_STORAGE_KEY, JSON.stringify(selection))
  } catch {
    // Storage may be unavailable (private mode); remembering the choice is optional.
  }
}

const hasOption = (list, key, value) => Boolean(value) && (list ?? []).some(item => String(item[key]) === String(value))

async function fetchCurrentClosureRequests(levels) {
  const ids = openOfferingIds(levels)
  if (ids.length === 0) return {}
  const entries = await Promise.all(ids.map(async (id) => {
    try {
      const params = new URLSearchParams({
        course_offering_id: String(id),
        per_page: '5',
      })
      const response = await apiRequest(`/v1/dean/course-offering-closures?${params.toString()}`)
      return [id, currentWorkflowRequest(pagedResourceRows(response))]
    } catch {
      return [id, null]
    }
  }))
  const map = {}
  entries.forEach(([id, row]) => {
    if (row) map[id] = row
  })
  return map
}

function InfoLine({ label, value }) {
  return (
    <div className="min-w-0">
      <p className="text-[11px] text-text-light font-semibold mb-0.5">{label}</p>
      <p className="text-[13.5px] text-text-dark font-semibold break-words">{displayValue(value)}</p>
    </div>
  )
}

function registrationState(offering) {
  if (!offering) {
    return {
      key: 'draft',
      label: 'غير محفوظ',
      className: 'bg-amber-500/10 text-amber-800 border-amber-500/20',
    }
  }
  if (offering.status === 'open') {
    return {
      key: 'open',
      label: 'مفتوح',
      className: 'bg-green-500/10 text-green-700 border-green-500/20',
    }
  }
  if (offering.status === 'closed') {
    if (offering.instructor_coverage && !instructorCoverageComplete(offering.instructor_coverage)) {
      return {
        key: 'pending_coverage',
        label: 'بانتظار اكتمال التكليف',
        className: 'bg-amber-500/10 text-amber-800 border-amber-500/20',
      }
    }
    return {
      key: 'closed',
      label: 'محفوظ — مغلق',
      className: 'bg-slate-500/10 text-slate-600 border-slate-500/25',
    }
  }
  return {
    key: 'other',
    label: offeringStatusLabel(offering.status),
    className: 'bg-red-500/10 text-red-700 border-red-500/20',
  }
}

function CourseCard({
  row,
  selectedSemesterId,
  semesterCode,
  canManage,
  canRequestException,
  canRequestClosure,
  busy,
  prepareError,
  closureRequest,
  onRemoveDraft,
  locallySelected,
  onToggleLocalSelection,
  minimumEnrollment,
  onMinimumEnrollmentChange,
  onSubmitGovernance,
  onToggleSelection,
  onManageOffering,
  onManageInstructors,
  onRequestException,
  onResubmitException,
  onRequestClosure,
  onResubmitClosure,
}) {
  const course = row.course
  const offering = row.offering
  const governance = offering?.semester_offering_governance
  const proposalEditable = governanceProposalEditable(governance)
  const minimumRequired = requiresSemesterOfferingMinimum(row, semesterCode)
  const mandatoryRegular = isRegularMandatoryCourse(row, semesterCode)
  const state = registrationState(offering)
  const coverage = offering?.instructor_coverage
  const coverageLabel = instructorCoverageSummary(coverage)
  const theoryName = instructorRoleTeacherName(coverage, 'theoretical')
  const practicalName = instructorRoleTeacherName(coverage, 'practical')
  const requiredRoles = coverage?.required_roles ?? []
  const exceptionRequest = offering?.exceptional_opening_request
  const exceptionStatus = exceptionRequest?.status
  const showExceptionRequest = canRequestException && state.key === 'pending_coverage'
    && (!exceptionRequest || exceptionStatus === 'returned' || exceptionStatus === 'superseded')
  const showExceptionStatus = Boolean(exceptionRequest)
    && state.key === 'pending_coverage'
    && exceptionStatus !== 'superseded'
  const closureStatus = closureRequest?.status
  const showClosureRequest = canRequestClosure && state.key === 'open'
    && canSubmitCurrentWorkflowRequest(closureRequest)
  const showClosureStatus = Boolean(closureRequest)
    && state.key === 'open'
    && closureStatus !== 'superseded'
  const advisory = advisorySemesterLabel(row, selectedSemesterId)
  const advisoryMatch = recommendedSemesterMatches(row, selectedSemesterId)
  const advisoryClass = advisoryMatch
    ? 'bg-primary/10 text-primary-dark border-primary/20'
    : advisory === 'الفصل الإرشادي غير محدد'
      ? 'bg-slate-500/10 text-slate-600 border-slate-500/20'
      : 'bg-amber-500/10 text-amber-800 border-amber-500/20'

  return (
    <article className="border border-primary/12 rounded-[14px] bg-white px-4 py-3.5 flex flex-col shadow-[0_1px_8px_rgba(26,46,16,0.04)]">
      <div className="min-w-0">
        <p className="font-mono text-[13px] font-black text-primary-dark">{displayValue(course?.course_code)}</p>
        <h4 className="text-[14px] font-extrabold text-text-dark mt-0.5 break-words">{displayValue(course?.course_name)}</h4>
      </div>

      <div className="flex items-center flex-wrap gap-1.5 mt-2.5">
        <CourseRequirementBadges classification={row.requirement_classification} compact />
        <span className="inline-block rounded-full border border-slate-500/20 bg-slate-500/10 px-2 py-0.5 text-[10.5px] font-bold text-slate-700">
          {row.course_type === 'mandatory' ? 'إجباري' : row.course_type === 'elective' ? 'اختياري' : 'نوع غير محدد'}
        </span>
        <span className={`inline-block text-[10.5px] font-bold px-2 py-0.5 rounded-full border ${state.className}`}>
          {state.label}
        </span>
        <span className={`inline-block text-[10.5px] font-bold px-2 py-0.5 rounded-full border ${advisoryClass}`}>
          {advisory}
        </span>
        {offering ? (
          <span className="inline-block text-[10.5px] font-bold px-2 py-0.5 rounded-full border bg-sky-500/10 text-sky-800 border-sky-500/20">
            الحوكمة: {governanceStatusLabel(governance?.status, governance?.materialized_at, offering?.status)}
          </span>
        ) : null}
      </div>

      <div className="flex items-center flex-wrap gap-x-3 gap-y-1 mt-2.5 text-[11.5px] text-text-light">
        <span><b className="text-text-dark">{displayValue(course?.credit_hours)}</b> ساعة</span>
      </div>

      <div className="mt-2 space-y-0.5 text-[11.5px] text-text-light">
        <p>{advisoryLevelLabel(row)}</p>
        <p>{advisorySemesterLabel(row, selectedSemesterId)}</p>
      </div>

      {offering && coverage && (
        <p className={`mt-2 text-[12px] font-bold ${instructorCoverageComplete(coverage) ? 'text-green-700' : 'text-amber-800'}`}>
          اكتمال المدرسين: {coverageLabel}
          {requiredRoles.includes('theoretical') ? ` · نظري: ${theoryName || '—'}` : ''}
          {requiredRoles.includes('practical') ? ` · عملي: ${practicalName || '—'}` : ''}
        </p>
      )}

      {governance?.return_note ? (
        <p className="mt-2 rounded-[9px] border border-amber-200 bg-amber-50 px-3 py-2 text-[12px] text-amber-900">
          ملاحظة الإعادة: {governance.return_note}
        </p>
      ) : null}

      {offering ? (
        <div className="mt-3">
          <OfficialTimetable schedule={offering.official_timetable} />
        </div>
      ) : null}

      {(minimumRequired && (!offering || (governance && proposalEditable) || (!governance && locallySelected))) ? (
        <label className="mt-3 flex flex-col gap-1">
          <span className="text-[11px] font-bold text-text-dark">الحد الأدنى للتسجيل</span>
          <input
            type="number"
            min="1"
            className="w-full rounded-[9px] border border-primary/20 px-3 py-2 text-[13px]"
            value={minimumEnrollment ?? ''}
            onChange={event => onMinimumEnrollmentChange(row.program_course_id, event.target.value)}
            disabled={!canManage || busy}
            required
          />
        </label>
      ) : governance?.minimum_enrollment ? (
        <p className="mt-2 text-[11.5px] text-text-light">الحد الأدنى للتسجيل: {governance.minimum_enrollment}</p>
      ) : null}

      {showExceptionStatus && (
        <div className="mt-2 rounded-[10px] border border-primary/15 bg-primary/[0.04] px-3 py-2 text-[12px] text-text-dark space-y-1">
          <p className="font-bold">طلب الفتح الاستثنائي: {requestStatusLabel(exceptionStatus)}</p>
          <p>علمي: {reviewStatusLabel(exceptionRequest.scientific_review?.status)}</p>
          <p>إداري: {reviewStatusLabel(exceptionRequest.administrative_review?.status)}</p>
        </div>
      )}

      {showClosureStatus && (
        <div className="mt-2 rounded-[10px] border border-primary/15 bg-primary/[0.04] px-3 py-2 text-[12px] text-text-dark space-y-1">
          <p className="font-bold">طلب إغلاق التسجيل: {requestStatusLabel(closureStatus)}</p>
          <p>علمي: {reviewStatusLabel(closureRequest.scientific_review?.status)}</p>
          <p>إداري: {reviewStatusLabel(closureRequest.administrative_review?.status)}</p>
        </div>
      )}

      {!offering && prepareError ? (
        <p className="mt-2 text-[12px] font-semibold text-amber-800">{prepareError}</p>
      ) : null}

      <div className="mt-3 flex flex-wrap gap-2">
        {!offering ? (
          mandatoryRegular ? (
            <span className="px-3 py-2 rounded-[10px] bg-primary/5 text-[12px] font-bold text-primary-dark">
              مقرر إجباري للفصل النظامي
            </span>
          ) : (
            <button
              type="button"
              className="px-3 py-2 border border-primary/20 rounded-[10px] text-[12.5px] font-bold text-text-gray hover:bg-primary/5"
              onClick={() => onRemoveDraft(row.program_course_id)}
            >
              إزالة
            </button>
          )
        ) : (
          <>
            <button
              type="button"
              className="px-3 py-2 bg-primary/15 text-primary-dark rounded-[10px] text-[12.5px] font-bold hover:bg-primary/22"
              onClick={() => onManageOffering(offering.course_offering_id)}
            >
              إدارة الطرح
            </button>
            {canManage && offering.status === 'closed' && proposalEditable ? (
              <button
                type="button"
                className="flex items-center justify-center gap-1.5 px-3 py-2 bg-primary text-white rounded-[10px] text-[12.5px] font-bold hover:enabled:bg-primary-dark disabled:opacity-40"
                onClick={() => onSubmitGovernance(row)}
                disabled={busy || governance?.is_selected !== true || !instructorCoverageComplete(coverage) || (minimumRequired && !Number(minimumEnrollment))}
              >
                {busy ? <FaSpinner className="animate-spin text-[11px]" aria-hidden="true" /> : <FaPaperPlane className="text-[11px]" aria-hidden="true" />}
                {governance?.status === 'returned' ? 'تصحيح وإعادة الإرسال' : 'إرسال للاعتماد العلمي'}
              </button>
            ) : null}
            {canManage && offering.status === 'closed' && proposalEditable && !mandatoryRegular ? (
              <button
                type="button"
                className="px-3 py-2 border border-primary/20 rounded-[10px] text-[12.5px] font-bold text-text-gray hover:bg-primary/5 disabled:opacity-40"
                onClick={() => onToggleSelection(row, !governance?.is_selected)}
                disabled={busy}
              >
                {governance?.is_selected ? 'إلغاء التحديد' : 'تحديد الطرح'}
              </button>
            ) : null}
            {canManage && offering.status === 'closed' && !governance && !mandatoryRegular ? (
              <button
                type="button"
                className="px-3 py-2 border border-primary/20 rounded-[10px] text-[12.5px] font-bold text-text-gray hover:bg-primary/5 disabled:opacity-40"
                onClick={() => onToggleLocalSelection(row.program_course_id, !locallySelected)}
                disabled={busy}
              >
                {locallySelected ? 'إزالة من التجهيز' : 'تحديد الطرح للتجهيز'}
              </button>
            ) : null}
            {canManage && state.key === 'pending_coverage' ? (
              <button
                type="button"
                className="px-3 py-2 bg-primary/15 text-primary-dark rounded-[10px] text-[12.5px] font-bold hover:bg-primary/22"
                onClick={() => onManageInstructors(offering.course_offering_id)}
              >
                إدارة تكليف المدرسين
              </button>
            ) : null}
            {showExceptionRequest ? (
              <button
                type="button"
                className="px-3 py-2 border border-primary/30 text-primary-dark rounded-[10px] text-[12.5px] font-bold hover:bg-primary/8 disabled:opacity-40"
                onClick={() => (exceptionStatus === 'returned' ? onResubmitException(row) : onRequestException(row))}
                disabled={busy}
              >
                {exceptionStatus === 'returned' ? 'إعادة إرسال طلب الفتح الاستثنائي' : 'طلب فتح استثنائي'}
              </button>
            ) : null}
            {showClosureRequest ? (
              <button
                type="button"
                className="px-3 py-2 border border-primary/30 text-primary-dark rounded-[10px] text-[12.5px] font-bold hover:bg-primary/8 disabled:opacity-40"
                onClick={() => (closureStatus === 'returned' ? onResubmitClosure(row) : onRequestClosure(row))}
                disabled={busy}
              >
                {closureStatus === 'returned' ? 'إعادة إرسال طلب الإغلاق' : 'طلب إغلاق التسجيل'}
              </button>
            ) : null}
          </>
        )}
      </div>
    </article>
  )
}

function AdvisoryCourseCard({ row, selectedSemesterId, selected }) {
  const course = row.course

  return (
    <article className="border border-primary/10 rounded-[12px] bg-primary/[0.02] px-3.5 py-3" dir="rtl">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="font-mono text-[12.5px] font-black text-primary-dark">{displayValue(course?.course_code)}</p>
          <p className="text-[13px] font-bold text-text-dark mt-0.5 break-words">{displayValue(course?.course_name)}</p>
        </div>
        {row.offering ? (
          <span className="shrink-0 text-[10px] font-bold px-2 py-0.5 rounded-full bg-green-500/10 text-green-700">محفوظ</span>
        ) : selected ? (
          <span className="shrink-0 text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-500/10 text-amber-800">محدد للتجهيز</span>
        ) : null}
      </div>
      <div className="mt-2 flex flex-wrap gap-1.5">
        <CourseRequirementBadges classification={row.requirement_classification} compact />
      </div>
      <p className="mt-2 text-[11.5px] text-text-light">{advisoryLevelLabel(row)}</p>
      <p className="mt-0.5 text-[11.5px] text-text-light">{advisorySemesterLabel(row, selectedSemesterId)}</p>
    </article>
  )
}

function AddCourseDialog({
  level,
  levels,
  draftIds,
  selectedSemesterId,
  failuresByCourse,
  onAdd,
  onClose,
}) {
  const [query, setQuery] = useState('')
  const [academicLevelId, setAcademicLevelId] = useState(level?.academic_level_id ?? '')
  const draftSet = new Set((draftIds ?? []).map(Number))
  const courses = catalogCoursesForAdvisoryLevel(levels, academicLevelId)
  const visible = (courses ?? []).filter(row => matchesCourseSearch(row, query))

  return (
    <div
      className="fixed inset-0 z-[80] flex items-end sm:items-center justify-center bg-black/45 p-0 sm:p-4"
      dir="rtl"
      role="dialog"
      aria-modal="true"
      aria-labelledby="dean-add-course-title"
      onClick={event => {
        if (event.target === event.currentTarget) onClose()
      }}
    >
      <div className="w-full sm:max-w-[560px] max-h-[96vh] overflow-y-auto bg-white rounded-t-[18px] sm:rounded-[18px] shadow-2xl">
        <div className="flex items-center justify-between border-b border-primary/10 px-5 py-4 sticky top-0 bg-white z-10">
          <h3 id="dean-add-course-title" className="text-[16px] font-black text-text-dark">
            إضافة مادة إلى هذا الفصل
          </h3>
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
          <label className="block text-[12px] font-bold text-text-dark">
            المستوى الإرشادي
            <select
              className="mt-1.5 w-full py-[11px] px-3 border-[1.5px] border-primary/20 rounded-[11px] bg-white text-[13px] text-text-dark outline-none focus:border-primary"
              value={academicLevelId}
              onChange={event => setAcademicLevelId(event.target.value)}
            >
              <option value="">كل المستويات</option>
              {(levels ?? []).filter(item => item.academic_level_id != null).map(item => (
                <option key={item.academic_level_id ?? item.level_name} value={item.academic_level_id ?? ''}>
                  {item.level_name}
                </option>
              ))}
            </select>
          </label>
          <input
            className="w-full py-[13px] px-4 border-[1.5px] border-primary/20 rounded-[13px] bg-white text-[14px] font-medium text-text-dark outline-none focus:border-primary focus:shadow-[0_0_0_4px_rgba(86,153,51,0.1)]"
            type="search"
            placeholder="ابحث باسم المادة أو رمزها"
            value={query}
            onChange={event => setQuery(event.target.value)}
          />

          {visible.length === 0 ? (
            <p className="text-[13px] text-text-light py-6 text-center">لا توجد مواد مطابقة للبحث والفلتر الإرشادي المحددين.</p>
          ) : (
            <div className="space-y-2">
              {visible.map(row => {
                const persisted = Boolean(row.offering)
                const added = draftSet.has(Number(row.program_course_id))
                const blocked = persisted || added
                return (
                  <div
                    key={row.program_course_id}
                    className="border border-primary/12 rounded-[14px] bg-white px-3.5 py-3 flex items-center justify-between gap-3"
                  >
                    <div className="min-w-0">
                      <p className="font-mono text-[12.5px] font-black text-primary-dark">
                        {displayValue(row.course?.course_code)}
                      </p>
                      <p className="text-[13.5px] font-extrabold text-text-dark break-words">
                        {displayValue(row.course?.course_name)}
                      </p>
                      <p className="text-[11.5px] text-text-light mt-1">
                        {displayValue(row.course?.credit_hours)} ساعات
                      </p>
                      {failuresByCourse?.[String(row.course?.course_id)]?.students_count > 0 ? (
                        <p className="text-[11.5px] font-bold text-amber-800 mt-1">
                          راسبون سابقاً: {failuresByCourse[String(row.course?.course_id)].students_count}
                        </p>
                      ) : null}
                      <p className="text-[11.5px] text-text-light mt-1">{advisoryLevelLabel(row)}</p>
                      <p className="text-[11.5px] text-text-light mt-0.5">{advisorySemesterLabel(row, selectedSemesterId)}</p>
                      {advisorySemesterDiffers(row, selectedSemesterId) ? (
                        <p className="text-[11.5px] leading-5 text-amber-800 mt-1.5">
                          هذه المادة موصى بها في فصل إرشادي مختلف، لكن يمكن طرحها في الفصل الأكاديمي المحدد.
                        </p>
                      ) : null}
                    </div>
                    <button
                      type="button"
                      className="shrink-0 px-3 py-2 bg-primary text-white rounded-[10px] text-[12.5px] font-bold hover:enabled:bg-primary-dark disabled:opacity-40"
                      disabled={blocked}
                      onClick={() => onAdd(row)}
                    >
                      {blocked ? (persisted ? (isRemovedFromPreparation(row) ? 'مُزالة — أرجعها من القائمة' : 'محفوظة') : 'مضافة') : 'إضافة إلى التجهيز'}
                    </button>
                  </div>
                )
              })}
            </div>
          )}
        </div>
      </div>
    </div>
  )
}

export default function DeanRegistrationOfferings() {
  const navigate = useNavigate()
  const canManageLocal = hasPermission(PERMISSIONS.semesterOfferingGovernanceManage)
  const canRequestException = hasPermission(PERMISSIONS.exceptionalOpenRequest)
  const canRequestClosure = hasPermission(PERMISSIONS.closureRequest)
  const [exceptionReason, setExceptionReason] = useState('')
  const [closureReason, setClosureReason] = useState('')

  const [options, setOptions] = useState({
    academic_years: [],
    semesters: [],
    departments: [],
    academic_programs: [],
  })
  const [college, setCollege] = useState(null)
  const [yearId, setYearId] = useState('')
  const [semesterId, setSemesterId] = useState('')
  const [departmentId, setDepartmentId] = useState('')
  const [programId, setProgramId] = useState('')
  const [previousFailures, setPreviousFailures] = useState({ programId: '', byCourse: {} })
  const [failuresDialogRow, setFailuresDialogRow] = useState(null)
  const [removalRow, setRemovalRow] = useState(null)
  const [planChoice, setPlanChoice] = useState(null)
  const [planOptions, setPlanOptions] = useState([])
  const [resolvedPlanId, setResolvedPlanId] = useState(null)
  const [pendingPlan, setPendingPlan] = useState(null)
  const planVersionId = planChoice?.programId === programId ? planChoice.id : ''
  const [levels, setLevels] = useState([])
  const [draftIds, setDraftIds] = useState([])
  const [minimumEnrollments, setMinimumEnrollments] = useState({})
  const [minimumReviews, setMinimumReviews] = useState([])
  const [minimumReviewNotes, setMinimumReviewNotes] = useState({})
  const [minimumReviewBusy, setMinimumReviewBusy] = useState({})
  const [prepareErrors, setPrepareErrors] = useState({})
  const [closureByOffering, setClosureByOffering] = useState({})
  const [context, setContext] = useState({ academic_year: null, semester: null })
  const [bootLoading, setBootLoading] = useState(true)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [noticeTone, setNoticeTone] = useState('success')
  const [catalogRefreshRequired, setCatalogRefreshRequired] = useState(false)
  const [busyIds, setBusyIds] = useState({})
  const [confirm, setConfirm] = useState(null)
  const [addLevel, setAddLevel] = useState(null)
  const [timetableEditor, setTimetableEditor] = useState(null)
  const savingRef = useRef(false)
  const canManageTeachers = hasPermission(PERMISSIONS.teachingStaffManage)
    || hasPermission(PERMISSIONS.teachingAssignmentsManage)
  const [filterGroup, setFilterGroup] = useState('all')
  const [expandedRowId, setExpandedRowId] = useState(null)
  const [assignOfferingId, setAssignOfferingId] = useState(null)
  const [sendPlan, setSendPlan] = useState(null)
  const [calendar, setCalendar] = useState({ yearId: '', events: [] })
  // Once the dean picks a semester, the calendar suggestion never overrides it.
  const semesterTouchedRef = useRef(false)

  const goToLogin = useCallback(() => navigate('/login', { replace: true }), [navigate])

  const handleRequestError = useCallback((requestError, fallback) => {
    if (requestError.status === 401) {
      goToLogin()
      return fallback
    }
    if (requestError.status === 403) {
      if (requestError.errorCode === 'program_outside_user_scope') {
        return requestError.message || 'ليس لديك صلاحية على هذا البرنامج.'
      }
      return requestError.message || 'ليس لديك صلاحية لإدارة إتاحة هذه المادة.'
    }
    if (requestError.status === 404) {
      return 'تعذّر الوصول إلى المادة المطلوبة.'
    }
    if (requestError.status === 409) {
      if (requestError.errorCode === 'offering_instructor_coverage_incomplete') {
        return requestError.message || 'لا يمكن فتح المادة قبل استكمال تكليف المدرسين المعتمدين.'
      }
      if (requestError.errorCode === 'exceptional_opening_not_required') {
        return requestError.message || 'تكليف المدرسين مكتمل. استخدم الفتح الاعتيادي.'
      }
      if (requestError.errorCode === 'exceptional_opening_duplicate_current') {
        return requestError.message || 'يوجد طلب فتح استثنائي حالي لنفس الطرح.'
      }
      if (requestError.errorCode === 'normal_opening_available') {
        return requestError.message || 'أصبح الفتح الاعتيادي متاحًا. استخدم فتح المادة الاعتيادي.'
      }
      if (requestError.errorCode === 'course_offering_closure_request_already_current') {
        return requestError.message || 'يوجد طلب إغلاق حالي لنفس الطرح.'
      }
      if (requestError.errorCode === 'course_offering_closure_workflow_required') {
        return requestError.message || 'لا يمكن إغلاق طرح مفتوح مباشرة. يجب إرسال طلب عبر مسار موافقة النائب العلمي والنائب الإداري.'
      }
      if (requestError.errorCode === 'course_offering_closure_reason_required') {
        return requestError.message || 'سبب طلب إغلاق طرح المادة مطلوب.'
      }
      return requestError.message || 'تعذّر تنفيذ العملية بسبب تغير حالة المادة. أعد تحميل البيانات وحاول مجددًا.'
    }
    if (requestError.status === 422) {
      if (requestError.errorCode === 'offering_teaching_components_undefined') {
        return requestError.message || 'لا يمكن فتح المادة لأن مكونات التدريس للمقرر غير محددة.'
      }
      return firstApiErrorMessage(requestError, fallback)
    }
    return fallback
  }, [goToLogin])

  useEffect(() => {
    let active = true

    async function boot() {
      setBootLoading(true)
      setError('')
      try {
        const response = await apiRequest('/v1/dean/registration-offerings')
        if (!active) return
        const data = response?.data ?? {}
        setOptions({
          academic_years: data.filter_options?.academic_years ?? [],
          semesters: data.filter_options?.semesters ?? [],
          departments: data.filter_options?.departments ?? [],
          academic_programs: data.filter_options?.academic_programs ?? [],
        })
        setCollege(data.college ?? null)
        // Land on a ready view: the dean's last selection when it is still
        // valid, otherwise the current year; a single program is preselected.
        const filterOptions = data.filter_options ?? {}
        const stored = readStoredSelection()
        const currentYear = (filterOptions.academic_years ?? []).find(year => year.is_current)
        if (stored && hasOption(filterOptions.academic_years, 'academic_year_id', stored.yearId)) {
          setYearId(String(stored.yearId))
          if (hasOption(filterOptions.semesters, 'semester_id', stored.semesterId)) {
            semesterTouchedRef.current = true
            setSemesterId(String(stored.semesterId))
          }
          if (hasOption(filterOptions.departments, 'department_id', stored.departmentId)) setDepartmentId(String(stored.departmentId))
          if (hasOption(filterOptions.academic_programs, 'academic_program_id', stored.programId)) setProgramId(String(stored.programId))
        } else if (currentYear) {
          setYearId(String(currentYear.academic_year_id))
        }
        const allPrograms = filterOptions.academic_programs ?? []
        if (allPrograms.length === 1) setProgramId(String(allPrograms[0].academic_program_id))
      } catch (requestError) {
        if (!active) return
        setError(handleRequestError(
          requestError,
          requestError.status === 403
            ? 'ليس لديك صلاحية لعرض مواد الكلية.'
            : 'تعذّر تحميل بيانات إتاحة المواد.',
        ))
      } finally {
        if (active) setBootLoading(false)
      }
    }

    boot()
    return () => { active = false }
  }, [handleRequestError])

  useEffect(() => {
    if (!yearId || !semesterId || !programId) return undefined

    let active = true

    async function loadCurriculum() {
      setLoading(true)
      setError('')
      try {
        const params = new URLSearchParams({
          academic_year_id: yearId,
          semester_id: semesterId,
          academic_program_id: programId,
          ...(planVersionId ? { academic_plan_version_id: planVersionId } : {}),
        })
        const response = await apiRequest(`/v1/dean/registration-offerings?${params.toString()}`)
        if (!active) return
        const data = response?.data ?? {}
        setLevels(data.levels ?? [])
        setPlanOptions(data.plan_options ?? [])
        setResolvedPlanId(data.academic_plan_version_id ?? null)
        setMinimumEnrollments(existingGovernanceMinimums(data.levels ?? []))
        setCollege(data.college ?? null)
        setContext({
          academic_year: data.academic_year ?? null,
          semester: data.semester ?? null,
        })
        setClosureByOffering(await fetchCurrentClosureRequests(data.levels ?? []))
        setCatalogRefreshRequired(false)
      } catch (requestError) {
        if (!active) return
        setLevels([])
        setError(handleRequestError(requestError, 'تعذّر تحميل خطة البرنامج.'))
      } finally {
        if (active) setLoading(false)
      }
    }

    loadCurriculum()
    return () => { active = false }
  }, [handleRequestError, programId, semesterId, yearId, planVersionId])

  // Students of the program who failed a course before and have not passed it
  // since. Read-only help for deciding which courses to open; a failure here
  // only hides the hint and never blocks the planner.
  useEffect(() => {
    if (!programId) return undefined

    let active = true

    async function loadPreviousFailures() {
      try {
        const response = await apiRequest(`/v1/dean/registration-offerings/previous-failures?academic_program_id=${encodeURIComponent(programId)}`)
        if (!active) return
        const byCourse = Object.fromEntries(
          (response?.data?.courses ?? []).map(entry => [String(entry.course_id), entry]),
        )
        setPreviousFailures({ programId: String(programId), byCourse })
      } catch {
        if (active) setPreviousFailures({ programId: String(programId), byCourse: {} })
      }
    }

    loadPreviousFailures()
    return () => { active = false }
  }, [programId])

  const failuresForCurrentProgram = previousFailures.programId === String(programId)
    ? previousFailures.byCourse
    : {}

  useEffect(() => {
    let active = true
    if (!yearId || !semesterId) { setMinimumReviews([]); return undefined }
    apiRequest(`/v1/dean/registration-offerings/minimum-enrollment?academic_year_id=${yearId}&semester_id=${semesterId}&per_page=100`)
      .then(response => { if (active) setMinimumReviews(response?.data?.data ?? []) })
      .catch(() => { if (active) setMinimumReviews([]) })
    return () => { active = false }
  }, [semesterId, yearId])

  async function recommendMinimum(review, recommendation) {
    const id = review.course_offering_minimum_enrollment_review_id
    setMinimumReviewBusy(current => ({ ...current, [id]: true }))
    try {
      await apiRequest(`/v1/dean/registration-offerings/minimum-enrollment/${id}/recommend`, { method: 'POST', body: JSON.stringify({ recommendation, notes: minimumReviewNotes[id] ?? '' }) })
      const response = await apiRequest(`/v1/dean/registration-offerings/minimum-enrollment?academic_year_id=${yearId}&semester_id=${semesterId}&per_page=100`)
      setMinimumReviews(response?.data?.data ?? [])
      setNotice('تم حفظ توصية الحد الأدنى وإرسالها ضمن مسار القرار المعتمد.')
    } catch (requestError) { setError(requestError?.message || 'تعذر حفظ توصية الحد الأدنى.') }
    finally { setMinimumReviewBusy(current => ({ ...current, [id]: false })) }
  }

  // The year's published calendar: the "course registration" window shown to
  // the dean, and the semester to preselect when none was chosen yet.
  useEffect(() => {
    if (!yearId) return undefined
    let active = true
    calendarApi.events(false, { academic_year_id: yearId })
      .then(response => {
        if (!active) return
        const events = Array.isArray(response?.data) ? response.data : (response?.data?.data ?? [])
        setCalendar({ yearId: String(yearId), events })
        const suggestion = suggestedSemesterId(events)
        if (suggestion && !semesterTouchedRef.current && hasOption(options.semesters, 'semester_id', suggestion)) {
          setSemesterId(current => current || suggestion)
        }
      })
      .catch(() => { if (active) setCalendar({ yearId: String(yearId), events: [] }) })
    return () => { active = false }
  }, [options.semesters, yearId])

  useEffect(() => {
    if (yearId) storeSelection({ yearId, semesterId, departmentId, programId })
  }, [departmentId, programId, semesterId, yearId])

  useEffect(() => {
    setFilterGroup('all')
    setExpandedRowId(null)
    setDraftIds([])
    setMinimumEnrollments({})
    setPrepareErrors({})
    setClosureByOffering({})
    setAddLevel(null)
    setNotice('')
    setCatalogRefreshRequired(false)
  }, [programId, semesterId, yearId, planVersionId])

  const programs = useMemo(() => {
    const all = options.academic_programs ?? []
    if (!departmentId) return all
    return all.filter(program => String(program.department_id) === String(departmentId))
  }, [departmentId, options.academic_programs])

  const selectedProgram = useMemo(
    () => programs.find(program => String(program.academic_program_id) === String(programId))
      || (options.academic_programs ?? []).find(program => String(program.academic_program_id) === String(programId)),
    [options.academic_programs, programId, programs],
  )

  const semesterCode = context.semester?.semester_code ?? ''

  const preparationDraftIds = useMemo(
    () => governancePreparationIds(levels, draftIds, semesterCode),
    [draftIds, levels, semesterCode],
  )

  const allTermRows = useMemo(
    () => actualTermPreparationRows(levels, preparationDraftIds),
    [levels, preparationDraftIds],
  )
  // Courses the dean removed from preparation stay out of the prepared list
  // (and out of "send"), and are listed separately so they can be put back.
  const actualTermRows = useMemo(() => allTermRows.filter(row => !isRemovedFromPreparation(row)), [allTermRows])
  const removedTermRows = useMemo(() => allTermRows.filter(isRemovedFromPreparation), [allTermRows])

  const preview = useMemo(
    () => governanceSavePreview(levels, preparationDraftIds),
    [levels, preparationDraftIds],
  )

  const registrationWindow = useMemo(
    () => (calendar.yearId === String(yearId) && semesterId ? registrationWindowFor(calendar.events, semesterId) : null),
    [calendar, semesterId, yearId],
  )
  const rowStates = useMemo(
    () => new Map(actualTermRows.map(row => [
      row.program_course_id,
      offeringRowState(row, semesterCode, minimumEnrollments[row.program_course_id]),
    ])),
    [actualTermRows, minimumEnrollments, semesterCode],
  )
  const counts = useMemo(
    () => groupCounts(actualTermRows, semesterCode, minimumEnrollments),
    [actualTermRows, minimumEnrollments, semesterCode],
  )
  const progress = useMemo(
    () => progressSteps(actualTermRows, semesterCode, registrationWindow, minimumEnrollments),
    [actualTermRows, minimumEnrollments, registrationWindow, semesterCode],
  )
  const nextSendPlan = useMemo(
    () => buildSendPlan(actualTermRows, semesterCode, minimumEnrollments),
    [actualTermRows, minimumEnrollments, semesterCode],
  )
  const sendableCount = nextSendPlan.submit.length + nextSendPlan.exception.length
  const visibleRows = filterGroup === 'all'
    ? actualTermRows
    : actualTermRows.filter(row => rowStates.get(row.program_course_id)?.group === filterGroup)

  const yearName = context.academic_year?.year_name
    || options.academic_years.find(year => String(year.academic_year_id) === String(yearId))?.year_name
  const semesterName = context.semester?.semester_name
    || options.semesters.find(semester => String(semester.semester_id) === String(semesterId))?.semester_name

  function showNotice(message, tone = 'success') {
    setNoticeTone(tone)
    setNotice(message)
  }

  function applyAdvisoryPlanClick() {
    const result = applyAdvisoryPlan(draftIds, levels, semesterId)
    if (result.kind === 'missing-metadata') {
      showNotice(result.notice || ADVISORY_NOTICE.missingMetadata, 'warning')
      return
    }
    if (result.kind === 'zero-match') {
      showNotice(result.notice || ADVISORY_NOTICE.zeroMatch, 'warning')
      return
    }
    setDraftIds(result.draftIds)
    showNotice(result.notice, 'success')
  }

  function openAssignment(offeringId) {
    if (!canManageTeachers) {
      navigate(`/dean/courses/${offeringId}`)
      return
    }
    setAssignOfferingId(offeringId)
  }

  function runRowAction(row, action) {
    const offeringId = row.offering?.course_offering_id
    if (!offeringId) return
    if (action === 'assign') openAssignment(offeringId)
    else if (action === 'submit' || action === 'resubmit') void submitGovernance(row)
    else if (action === 'view') navigate(`/dean/courses/${offeringId}`)
  }

  async function afterAssignmentSaved() {
    setAssignOfferingId(null)
    try {
      await reloadCatalog()
      showNotice('تم إرسال طلب التكليف إلى النائب العلمي. يمكنك الآن إرسال المادة للاعتماد دون انتظار اعتماد التكليف.')
    } catch {
      setCatalogRefreshRequired(true)
    }
  }

  function addCourseToDraft(row) {
    setDraftIds(current => uniqueProgramCourseIds([...(current ?? []), row.program_course_id]))
    const code = displayValue(row.course?.course_code)
    showNotice(`تمت إضافة ${code}. احفظ المواد من الزر أسفل الجدول.`)
    setAddLevel(null)
  }

  function courseCard(row) {
    return (
      <CourseCard
        key={row.program_course_id}
        row={row}
        selectedSemesterId={semesterId}
        semesterCode={semesterCode}
        canManage={canManageLocal}
        canRequestException={canRequestException}
        canRequestClosure={canRequestClosure}
        busy={Boolean(busyIds[`pc-${row.program_course_id}`] || (row.offering && busyIds[`off-${row.offering.course_offering_id}`]) || busyIds.bulk || (row.offering && busyIds[`cl-${row.offering.course_offering_id}`]))}
        prepareError={prepareErrors[row.program_course_id]}
        closureRequest={row.offering ? closureByOffering[row.offering.course_offering_id] : null}
        onRemoveDraft={id => setDraftIds(current => current.filter(item => Number(item) !== Number(id)))}
        locallySelected={preparationDraftIds.includes(Number(row.program_course_id))}
        onToggleLocalSelection={(id, selected) => setDraftIds(current => selected
          ? uniqueProgramCourseIds([...(current ?? []), id])
          : current.filter(item => Number(item) !== Number(id)))}
        minimumEnrollment={minimumEnrollments[row.program_course_id] ?? row.offering?.semester_offering_governance?.minimum_enrollment ?? ''}
        onMinimumEnrollmentChange={(id, value) => setMinimumEnrollments(current => ({ ...current, [id]: value }))}
        onSubmitGovernance={item => { void submitGovernance(item) }}
        onToggleSelection={(item, selected) => { void updateGovernanceSelection(item, selected) }}
        onManageOffering={id => navigate(`/dean/courses/${id}`)}
        onManageInstructors={id => openAssignment(id)}
        onRequestException={item => {
          setExceptionReason('')
          setConfirm({
            type: 'exception',
            key: `ex-${item.offering.course_offering_id}`,
            row: item,
          })
        }}
        onResubmitException={item => {
          setExceptionReason(item.offering?.exceptional_opening_request?.reason || '')
          setConfirm({
            type: 'exception-resubmit',
            key: `ex-${item.offering.course_offering_id}`,
            row: item,
          })
        }}
        onRequestClosure={item => {
          setClosureReason('')
          setConfirm({
            type: 'closure',
            key: `cl-${item.offering.course_offering_id}`,
            row: item,
          })
        }}
        onResubmitClosure={item => {
          const current = closureByOffering[item.offering.course_offering_id]
          setClosureReason(current?.reason || '')
          setConfirm({
            type: 'closure-resubmit',
            key: `cl-${item.offering.course_offering_id}`,
            row: item,
          })
        }}
      />
    )
  }

  async function submitGovernance(row) {
    if (savingRef.current || !row.offering) return
    const offeringId = row.offering.course_offering_id
    const key = `off-${offeringId}`
    savingRef.current = true
    setBusyIds(current => ({ ...current, [key]: true }))
    setError('')
    try {
      const minimum = minimumEnrollments[row.program_course_id]
      await apiRequest(`/v1/dean/registration-offerings/${offeringId}/proposal`, {
        method: 'PUT',
        body: JSON.stringify({
          is_selected: true,
          minimum_enrollment: minimum === '' || minimum == null ? null : Number(minimum),
        }),
      })
      const response = await apiRequest(`/v1/dean/registration-offerings/${offeringId}/submit`, {
        method: 'POST',
      })
      await reloadCatalog()
      showNotice(response?.message || 'تم إرسال الطرح إلى نائب الرئيس العلمي.')
    } catch (requestError) {
      setError(handleRequestError(requestError, 'تعذّر إرسال الطرح إلى نائب الرئيس العلمي.'))
    } finally {
      savingRef.current = false
      setBusyIds(current => {
        const next = { ...current }
        delete next[key]
        return next
      })
    }
  }

  async function updateGovernanceSelection(row, selected) {
    if (savingRef.current || !row.offering) return
    const offeringId = row.offering.course_offering_id
    const key = `off-${offeringId}`
    savingRef.current = true
    setBusyIds(current => ({ ...current, [key]: true }))
    setError('')
    try {
      const minimum = minimumEnrollments[row.program_course_id]
      // Without minimum_enrollment the server keeps the stored value, so a
      // course removed from preparation comes back with its minimum intact.
      await apiRequest(`/v1/dean/registration-offerings/${offeringId}/proposal`, {
        method: 'PUT',
        body: JSON.stringify({
          is_selected: selected,
          ...(selected && minimum !== '' && minimum != null ? { minimum_enrollment: Number(minimum) } : {}),
        }),
      })
      await reloadCatalog()
      showNotice(selected
        ? 'أُعيدت المادة إلى التجهيز.'
        : 'أُزيلت المادة من التجهيز. يمكنك إرجاعها من قسم «مواد أُزيلت من التجهيز».')
    } catch (requestError) {
      setError(handleRequestError(requestError, 'تعذّر حفظ إعدادات الطرح الفصلي.'))
    } finally {
      savingRef.current = false
      setBusyIds(current => {
        const next = { ...current }
        delete next[key]
        return next
      })
    }
  }

  async function runException(key, request, programCourseId, successFallback) {
    if (savingRef.current) return
    savingRef.current = true
    setBusyIds(current => ({ ...current, [key]: true }))
    setError('')
    try {
      const response = await request()
      const exceptionRequest = response?.data ?? null
      setLevels(current => current.map(level => ({
        ...level,
        courses: (level.courses ?? []).map(row => (
          row.program_course_id === programCourseId && row.offering
            ? { ...row, offering: { ...row.offering, exceptional_opening_request: exceptionRequest } }
            : row
        )),
      })))
      showNotice(response?.message || successFallback)
      setConfirm(null)
      setExceptionReason('')
    } catch (requestError) {
      setError(handleRequestError(requestError, 'تعذّر إرسال طلب الفتح الاستثنائي.'))
    } finally {
      savingRef.current = false
      setBusyIds(current => {
        const next = { ...current }
        delete next[key]
        return next
      })
    }
  }

  async function runClosure(key, request, offeringId, successFallback) {
    if (savingRef.current) return
    savingRef.current = true
    setBusyIds(current => ({ ...current, [key]: true }))
    setError('')
    try {
      const response = await request()
      const closureRequest = response?.data ?? null
      if (closureRequest) {
        setClosureByOffering(current => ({
          ...current,
          [offeringId]: closureRequest,
        }))
      }
      showNotice(successFallback || CLOSURE_REQUEST_SUBMITTED)
      setConfirm(null)
      setClosureReason('')
    } catch (requestError) {
      setError(handleRequestError(requestError, 'تعذّر إرسال طلب إغلاق التسجيل.'))
    } finally {
      savingRef.current = false
      setBusyIds(current => {
        const next = { ...current }
        delete next[key]
        return next
      })
    }
  }

  async function reloadCatalog() {
    if (!yearId || !semesterId || !programId) return
    const params = new URLSearchParams({
      academic_year_id: yearId,
      semester_id: semesterId,
      academic_program_id: programId,
      ...(planVersionId ? { academic_plan_version_id: planVersionId } : {}),
    })
    const response = await apiRequest(`/v1/dean/registration-offerings?${params.toString()}`)
    const data = response?.data ?? {}
    setLevels(data.levels ?? [])
    setPlanOptions(data.plan_options ?? [])
    setResolvedPlanId(data.academic_plan_version_id ?? null)
    setMinimumEnrollments(existingGovernanceMinimums(data.levels ?? []))
    setCollege(data.college ?? null)
    setContext({
      academic_year: data.academic_year ?? null,
      semester: data.semester ?? null,
    })
    setClosureByOffering(await fetchCurrentClosureRequests(data.levels ?? []))
  }

  function applySavedTimetable(offeringId, description) {
    setLevels(current => current.map(level => ({
      ...level,
      courses: (level.courses ?? []).map(row => Number(row.offering?.course_offering_id) === Number(offeringId)
        ? { ...row, offering: { ...row.offering, official_timetable: description } }
        : row),
    })))
  }

  // Executes the plan the dean confirmed (see buildSendPlan); nothing outside
  // it is sent. The server re-validates every request.
  async function sendAllToVicePresident(plan) {
    if (savingRef.current) return
    if (!plan || plan.submit.length + plan.exception.length === 0) {
      showNotice('لا يوجد ما يُرسل الآن. المواد المفتوحة أو المرسلة سابقًا لا تُرسل مرة ثانية.', 'warning')
      setSendPlan(null)
      return
    }

    const exceptionReason = 'استثناء تلقائي: مادة إجبارية بدون مدرس، تُفتح للتسجيل إلى حين تأمين مدرس.'
    savingRef.current = true
    setBusyIds(current => ({ ...current, bulk: true }))
    setError('')
    let sent = 0
    let exceptions = 0
    const failed = []

    try {
      for (const row of plan.submit) {
        const offering = row.offering
        try {
          const minimum = minimumEnrollments[row.program_course_id]
          await apiRequest(`/v1/dean/registration-offerings/${offering.course_offering_id}/proposal`, {
            method: 'PUT',
            body: JSON.stringify({
              is_selected: true,
              minimum_enrollment: minimum === '' || minimum == null ? null : Number(minimum),
            }),
          })
          await apiRequest(`/v1/dean/registration-offerings/${offering.course_offering_id}/submit`, { method: 'POST' })
          sent += 1
        } catch {
          failed.push(displayValue(row.course?.course_code))
        }
      }
      for (const row of plan.exception) {
        const offering = row.offering
        const existing = offering.exceptional_opening_request
        try {
          if (existing?.status === 'returned') {
            await apiRequest(`/v1/dean/course-offering-exceptions/${existing.course_offering_exception_request_id}/resubmit`, {
              method: 'POST',
              body: JSON.stringify({ reason: exceptionReason }),
            })
          } else {
            await apiRequest('/v1/dean/course-offering-exceptions', {
              method: 'POST',
              body: JSON.stringify({
                course_offering_id: offering.course_offering_id,
                reason: exceptionReason,
              }),
            })
          }
          exceptions += 1
        } catch {
          failed.push(displayValue(row.course?.course_code))
        }
      }
      await reloadCatalog()
      const parts = [`تم إرسال ${sent} مادة للاعتماد العلمي`]
      if (exceptions) parts.push(`${exceptions} طلب فتح استثنائي لمواد إجبارية بلا مدرس`)
      if (plan.skipped.length) parts.push(`${plan.skipped.length} لم تُرسل (تجدها بتصفية «ينقصها مدرس» أو «جاهزة للإرسال»)`)
      if (failed.length) parts.push(`تعذّر إرسال: ${failed.join('، ')}`)
      showNotice(parts.join('. '), failed.length ? 'warning' : 'success')
    } finally {
      savingRef.current = false
      setSendPlan(null)
      setBusyIds(current => {
        const next = { ...current }
        delete next.bulk
        return next
      })
    }
  }

  async function savePreparation() {
    if (savingRef.current) return
    savingRef.current = true
    setBusyIds(current => ({ ...current, bulk: true }))
    setError('')
    setNotice('')
    try {
      const execution = await executeBulkPreparationPhases({
        mutate: async () => {
          const response = await apiRequest('/v1/dean/registration-offerings/bulk-prepare', {
            method: 'POST',
            body: JSON.stringify({
              academic_program_id: Number(programId),
              ...(resolvedPlanId ? { academic_plan_version_id: Number(resolvedPlanId) } : {}),
              academic_year_id: Number(yearId),
              semester_id: Number(semesterId),
              mode: 'selected',
              program_course_ids: preview.programCourseIds,
              minimum_enrollments: Object.fromEntries(
                preview.programCourseIds
                  .filter(id => minimumEnrollments[id] !== '' && minimumEnrollments[id] != null)
                  .map(id => [String(id), Number(minimumEnrollments[id])]),
              ),
            }),
          })
          return response?.data ?? {}
        },
        refresh: reloadCatalog,
      })

      if (execution.kind === 'mutation-failed') {
        setError(handleRequestError(execution.error, 'تعذّر تجهيز طروحات المواد.'))
        return
      }

      const { outcome } = execution
      setDraftIds(outcome.draftIds)
      setPrepareErrors(outcome.prepareErrors)

      if (execution.kind === 'refresh-failed') {
        setCatalogRefreshRequired(true)
        return
      }

      setCatalogRefreshRequired(false)
      showNotice(outcome.notice, outcome.tone)
    } finally {
      savingRef.current = false
      setBusyIds(current => {
        const next = { ...current }
        delete next.bulk
        return next
      })
    }
  }

  async function refreshPreparationCatalog() {
    if (busyIds.catalogRefresh) return
    setBusyIds(current => ({ ...current, catalogRefresh: true }))
    setError('')
    try {
      await reloadCatalog()
      setCatalogRefreshRequired(false)
      showNotice('تم تحديث عرض الطروحات من الخادم.')
    } catch {
      setCatalogRefreshRequired(true)
      setNotice('')
    } finally {
      setBusyIds(current => {
        const next = { ...current }
        delete next.catalogRefresh
        return next
      })
    }
  }

  const confirmBusy = confirm
    ? Boolean(busyIds[confirm.key])
    : false

  if (bootLoading) {
    return (
      <div className="flex flex-col items-center justify-center gap-3 py-24 text-primary-light" dir="rtl">
        <FaSpinner className="text-[28px] animate-[spin_0.7s_linear_infinite]" aria-hidden="true" />
        <span className="text-[14px] font-medium">جاري التحميل…</span>
      </div>
    )
  }

  // One view model per prepared row, shared by the desktop table and the mobile cards.
  function rowView(row) {
    const offering = row.offering
    const state = rowStates.get(row.program_course_id)
    const action = state.action === 'assign' && !canManageTeachers ? 'view' : state.action
    const coverage = offering?.instructor_coverage
    const pendingRoles = offering?.pending_assignment_roles ?? []
    const minimum = minimumEnrollments[row.program_course_id] ?? ''
    const busy = Boolean(busyIds.bulk || (offering && busyIds[`off-${offering.course_offering_id}`]))
    return {
      state,
      action,
      minimum,
      busy,
      sendBlocked: (action === 'submit' || action === 'resubmit')
        && (!canManageLocal || (state.needsMinimum && !(Number(minimum) >= 1))),
      expanded: expandedRowId === row.program_course_id,
      failuresCount: failuresForCurrentProgram[String(row.course?.course_id)]?.students_count ?? 0,
      teachers: (coverage?.required_roles ?? []).map(role => {
        const name = instructorRoleTeacherName(coverage, role)
        const label = role === 'practical' ? 'عملي' : 'نظري'
        return `${label}: ${name || (pendingRoles.includes(role) ? 'مقترح — بانتظار النائب العلمي' : '—')}`
      }),
    }
  }

  function renderCourseName(row, view) {
    return (
      <>
        <span className="font-mono font-black text-primary-dark">{displayValue(row.course?.course_code)}</span>
        <span className="block font-bold text-text-dark">{displayValue(row.course?.course_name)}</span>
        {view.failuresCount > 0 ? (
          <button
            type="button"
            className="block mt-1 text-[12px] font-bold text-amber-800 hover:underline"
            onClick={() => setFailuresDialogRow(row)}
          >
            راسبون سابقاً: {view.failuresCount} — عرض
          </button>
        ) : null}
      </>
    )
  }

  function renderRowStatus(view) {
    return (
      <>
        <span className={`inline-block rounded-full border px-2 py-0.5 text-[11.5px] font-bold ${ROW_TONES[view.state.tone]}`}>
          {view.state.label}
        </span>
        {view.state.hint ? <span className="mt-1 block text-[11.5px] text-text-light">{view.state.hint}</span> : null}
      </>
    )
  }

  function renderTeachers(view) {
    return view.teachers.length ? view.teachers.map(name => <span key={name} className="block">{name}</span>) : '—'
  }

  function renderRowActions(row, view) {
    const offering = row.offering
    const { action, state } = view
    return (
      <div className="flex flex-wrap items-center gap-1.5">
        {state.needsMinimum && canManageLocal ? (
          <label className="flex items-center gap-1 text-[11.5px] font-bold text-text-dark">
            الحد الأدنى
            <input
              type="number"
              min="1"
              className="w-16 rounded-[8px] border border-primary/20 px-2 py-1 text-[12.5px]"
              value={view.minimum}
              onChange={event => setMinimumEnrollments(current => ({ ...current, [row.program_course_id]: event.target.value }))}
              disabled={view.busy}
              aria-label={`الحد الأدنى للتسجيل في ${displayValue(row.course?.course_code)}`}
            />
          </label>
        ) : null}
        {action ? (
          <button
            type="button"
            className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[10px] text-[12px] font-bold disabled:opacity-40 ${
              action === 'view'
                ? 'border border-primary/20 text-primary-dark hover:bg-primary/5'
                : 'bg-primary text-white hover:enabled:bg-primary-dark'
            }`}
            disabled={view.busy || view.sendBlocked}
            onClick={() => runRowAction(row, action)}
          >
            {view.busy && action !== 'view' ? <FaSpinner className="animate-spin text-[10px]" aria-hidden="true" /> : null}
            {ROW_ACTION_LABELS[action]}
          </button>
        ) : null}
        {offering ? (
          <button
            type="button"
            className="px-2 py-1.5 text-[12px] font-bold text-text-gray hover:text-primary-dark"
            aria-expanded={view.expanded}
            onClick={() => setExpandedRowId(view.expanded ? null : row.program_course_id)}
          >
            {view.expanded ? 'إخفاء التفاصيل' : 'التفاصيل'}
          </button>
        ) : null}
        {canManageLocal && canRemoveFromPreparation(row, semesterCode) ? (
          <button
            type="button"
            className="px-2 py-1.5 text-[12px] font-bold text-text-gray hover:text-red-700 disabled:opacity-40"
            disabled={view.busy}
            onClick={() => (offering
              ? setRemovalRow(row)
              : setDraftIds(current => current.filter(item => Number(item) !== Number(row.program_course_id))))}
          >
            إزالة من التجهيز
          </button>
        ) : null}
      </div>
    )
  }

  const primaryAction = preview.creating > 0
    ? { kind: 'save', label: `حفظ المواد غير المحفوظة (${preview.creating})` }
    : { kind: 'send', label: `إرسال للاعتماد العلمي (${sendableCount})` }
  const primaryHint = preview.creating > 0
    ? 'احفظ المواد أولًا؛ بعد الحفظ تستطيع تكليف المدرسين وإرسالها.'
    : sendableCount > 0
      ? 'قبل الإرسال تظهر لك قائمة بما سيُرسل وما لن يُرسل.'
      : counts.teachers > 0
        ? 'لا يوجد ما يُرسل الآن: كلّف مدرسين للمواد التي ينقصها مدرس.'
        : 'لا يوجد ما يُرسل الآن.'

  return (
    <div dir="rtl">
      <div className="mb-5">
        <h2 className="text-[20px] font-black text-text-dark mb-[3px]">طرح مواد الفصل</h2>
        <p className="text-[12.5px] text-text-light">
          اختر المواد، وكلّف مدرسيها، ثم أرسلها إلى النائب العلمي. في كل صف تجد حالة المادة والخطوة التالية المطلوبة منك.
        </p>
        <details className="mt-3 rounded-[12px] border border-primary/12 bg-primary/[0.03] px-3.5 py-2.5">
          <summary className="cursor-pointer text-[13px] font-bold text-text-dark">
            كيف يتم طرح مواد الفصل؟ الخطوات بالترتيب
          </summary>
          <ol className="mt-2.5 list-decimal ps-5 space-y-1.5 text-[12.5px] text-text-dark leading-relaxed">
            {DEAN_OFFERING_STEPS.map(item => (
              <li key={item.title}>
                <span className="font-bold">{item.title}:</span> {item.text}
              </li>
            ))}
          </ol>
        </details>
      </div>

      {college?.college_name && (
        <p className="text-[13px] font-semibold text-primary-dark mb-4">
          {college.college_name}
        </p>
      )}

      <div className="bg-white border border-primary/12 rounded-[16px] p-4 mb-5 shadow-[0_2px_10px_rgba(26,46,16,0.05)]">
        <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
          <label className="flex flex-col gap-1.5 min-w-0">
            <span className="text-[12px] font-bold text-text-dark">السنة الأكاديمية</span>
            <select
              className="px-3 py-2.5 border border-primary/20 rounded-[10px] text-[13.5px] outline-none focus:border-primary"
              value={yearId}
              onChange={event => {
                semesterTouchedRef.current = false
                setYearId(event.target.value)
                setSemesterId('')
              }}
            >
              <option value="">اختر السنة</option>
              {(options.academic_years ?? []).map(year => (
                <option key={year.academic_year_id} value={year.academic_year_id}>{year.year_name}</option>
              ))}
            </select>
          </label>
          <label className="flex flex-col gap-1.5 min-w-0">
            <span className="text-[12px] font-bold text-text-dark">الفصل</span>
            <select
              className="px-3 py-2.5 border border-primary/20 rounded-[10px] text-[13.5px] outline-none focus:border-primary disabled:opacity-50"
              value={semesterId}
              onChange={event => {
                semesterTouchedRef.current = true
                setSemesterId(event.target.value)
              }}
              disabled={!yearId}
            >
              <option value="">اختر الفصل</option>
              {(options.semesters ?? []).map(semester => (
                <option key={semester.semester_id} value={semester.semester_id}>{semester.semester_name}</option>
              ))}
            </select>
          </label>
          <label className="flex flex-col gap-1.5 min-w-0">
            <span className="text-[12px] font-bold text-text-dark">القسم</span>
            <select
              className="px-3 py-2.5 border border-primary/20 rounded-[10px] text-[13.5px] outline-none focus:border-primary"
              value={departmentId}
              onChange={event => {
                const next = event.target.value
                const matching = (options.academic_programs ?? [])
                  .filter(program => !next || String(program.department_id) === String(next))
                setDepartmentId(next)
                setProgramId(matching.length === 1 ? String(matching[0].academic_program_id) : '')
              }}
            >
              <option value="">كل الأقسام</option>
              {(options.departments ?? []).map(department => (
                <option key={department.department_id} value={department.department_id}>{department.department_name}</option>
              ))}
            </select>
          </label>
          <label className="flex flex-col gap-1.5 min-w-0">
            <span className="text-[12px] font-bold text-text-dark">البرنامج</span>
            <select
              className="px-3 py-2.5 border border-primary/20 rounded-[10px] text-[13.5px] outline-none focus:border-primary disabled:opacity-50"
              value={programId}
              onChange={event => setProgramId(event.target.value)}
              disabled={!yearId || !semesterId}
            >
              <option value="">اختر البرنامج</option>
              {programs.map(program => (
                <option key={program.academic_program_id} value={program.academic_program_id}>{program.program_name}</option>
              ))}
            </select>
          </label>
        </div>
      </div>

      {!loading && programId && planOptions.length > 1 && <label className="mb-5 flex flex-col gap-1.5 rounded-[14px] border border-primary/12 bg-white p-4">
        <span className="text-[12px] font-bold text-text-dark">الخطة الدراسية التي تُختار منها المواد</span>
        <select className="rounded-[10px] border border-primary/20 px-3 py-2.5 text-[13.5px]" value={resolvedPlanId ?? ''} disabled={Object.values(busyIds).some(Boolean)} onChange={e => {
          const next = e.target.value
          if (next === String(resolvedPlanId) || savingRef.current) return
          setPendingPlan(next)
        }}>
          {planOptions.map(plan => <option key={plan.academic_plan_version_id} value={plan.academic_plan_version_id}>{plan.label} — {plan.status === 'transitional' ? 'مرجع انتقالي — ليس اعتمادًا تاريخيًا' : 'خطة معتمدة'}</option>)}
        </select>
        <p className="text-[12px] text-text-light">يحدد المواد المعروضة للاختيار فقط؛ أهلية كل طالب تعتمد خطته الفعلية.</p>
      </label>}
      {pendingPlan !== null && <DeanConfirmDialog title="تغيير الخطة المصدر" warning="ستبقى الطروحات المحفوظة كما هي؛ سيُفرغ التجهيز المحلي غير المحفوظ قبل تحميل مواد الخطة المختارة." confirmLabel="تغيير الخطة" confirmTone="primary" busy={false} onCancel={() => setPendingPlan(null)} onConfirm={() => { if (savingRef.current) return; setPlanChoice({ programId, id: pendingPlan }); setPendingPlan(null); setLevels([]) }} />}

      {semesterId && registrationWindow ? (
        <div className={`mb-4 rounded-[12px] px-[18px] py-3 text-[13px] font-semibold border ${
          registrationWindow.state === 'none'
            ? 'bg-amber-50 text-amber-800 border-amber-200'
            : registrationWindow.state === 'open'
              ? 'bg-green-500/8 border-green-500/25 text-green-700'
              : 'bg-primary/[0.03] border-primary/12 text-text-dark'
        }`}
        >
          {registrationWindow.state === 'none' && (
            <>
              لم يُنشر موعد «تسجيل المقررات» لهذا الفصل في التقويم الأكاديمي، فلن يتمكن الطلاب من التسجيل حتى بعد اعتماد المواد.
              {' '}
              <button type="button" className="font-bold underline" onClick={() => navigate('/dean/calendar')}>عرض التقويم</button>
            </>
          )}
          {registrationWindow.state === 'upcoming' && `يبدأ تسجيل الطلاب في ${shortDate(registrationWindow.startsAt)} وينتهي في ${shortDate(registrationWindow.endsAt)}. أرسل المواد قبل ذلك ليتسع وقت الاعتماد.`}
          {registrationWindow.state === 'open' && `تسجيل الطلاب جارٍ حتى ${shortDate(registrationWindow.endsAt)}.`}
          {registrationWindow.state === 'ended' && `انتهى تسجيل الطلاب لهذا الفصل في ${shortDate(registrationWindow.endsAt)}.`}
        </div>
      ) : null}

      {notice && (
        <div className={`mb-4 rounded-[12px] px-[18px] py-3 text-[13.5px] font-semibold whitespace-pre-line ${
          noticeTone === 'warning'
            ? 'bg-amber-50 text-amber-800 border border-amber-200'
            : 'bg-green-500/8 border border-green-500/25 text-green-700'
        }`}
        >
          {notice}
        </div>
      )}

      {error && (
        <div className="mb-4 bg-red-500/6 border border-red-500/25 rounded-[12px] px-[18px] py-3 text-[13.5px] text-red-600">
          ⚠ {error}
        </div>
      )}

      {catalogRefreshRequired && (
        <div className="mb-4 rounded-[12px] px-[18px] py-3 bg-amber-50 text-amber-800 border border-amber-200">
          <p className="text-[13.5px] font-semibold whitespace-pre-line">{BULK_PREPARE_REFRESH_WARNING}</p>
          <button
            type="button"
            className="mt-3 px-3 py-2 bg-white border border-amber-300 rounded-[9px] text-[12.5px] font-bold hover:bg-amber-100 disabled:opacity-40"
            disabled={Boolean(busyIds.catalogRefresh)}
            onClick={() => { void refreshPreparationCatalog() }}
          >
            {busyIds.catalogRefresh ? 'جاري إعادة التحميل' : 'إعادة تحميل الحالة'}
          </button>
        </div>
      )}

      {minimumReviews.length > 0 ? (
        <section className="rounded-[18px] border border-amber-200 bg-white p-5" dir="rtl">
          <h2 className="text-[16px] font-black text-text-dark">مراجعة الحد الأدنى للتسجيل</h2>
          <p className="mt-1 text-[12px] text-text-light">العميد يرفع توصية فقط؛ القرار النهائي للنائب العلمي، والإغلاق الرسمي يبقى خاضعاً لاعتماد النائب الإداري.</p>
          <div className="mt-3 space-y-3">{minimumReviews.map(review => {
            const id = review.course_offering_minimum_enrollment_review_id
            const actionable = ['under_minimum', 'dean_recommended'].includes(review.status)
            return <div key={id} className="rounded-[12px] border border-primary/12 p-3"><p className="text-[13px] font-bold">{review.course?.course_code} — {review.course?.course_name}</p><p className="text-[12px] text-text-light">المسجلون: {review.enrolled_count_snapshot} / الحد الأدنى: {review.minimum_enrollment_snapshot} · الحالة: {review.status}</p>{actionable && canManageLocal ? <div className="mt-2 flex flex-wrap gap-2"><input value={minimumReviewNotes[id] ?? ''} onChange={event => setMinimumReviewNotes(current => ({ ...current, [id]: event.target.value }))} placeholder="سبب التوصية" className="min-w-[260px] rounded-[9px] border border-primary/20 px-3 py-2 text-[12px]"/><button disabled={minimumReviewBusy[id] || (minimumReviewNotes[id] ?? '').trim().length < 8} onClick={() => recommendMinimum(review, 'continue')} className="rounded-[9px] border border-primary/25 px-3 py-2 text-[12px] font-bold text-primary">التوصية بالاستمرار</button><button disabled={minimumReviewBusy[id] || (minimumReviewNotes[id] ?? '').trim().length < 8} onClick={() => recommendMinimum(review, 'cancel')} className="rounded-[9px] border border-red-200 px-3 py-2 text-[12px] font-bold text-red-700">التوصية بالإلغاء</button></div> : null}</div>
          })}</div>
        </section>
      ) : null}

      {!yearId || !semesterId || !programId ? (
        <p className="text-[13.5px] text-text-light bg-white border border-primary/12 rounded-[14px] px-4 py-8 text-center">
          اختر السنة الأكاديمية والفصل والبرنامج لعرض مواد الفصل.
        </p>
      ) : loading ? (
        <div className="flex flex-col items-center justify-center gap-3 py-16 text-primary-light">
          <FaSpinner className="text-[26px] animate-[spin_0.7s_linear_infinite]" aria-hidden="true" />
          <span className="text-[13.5px] font-medium">جاري تحميل مواد الخطة…</span>
        </div>
      ) : (
        <>
          <ol className="mb-5 flex gap-2 overflow-x-auto pb-1 sm:grid sm:grid-cols-5 sm:overflow-visible sm:pb-0" aria-label="مراحل طرح الفصل">
            {progress.steps.map((step, index) => {
              const current = progress.current === step.key
              return (
                <li key={step.key} className="min-w-[150px] flex-1 sm:min-w-0">
                  <button
                    type="button"
                    onClick={() => setFilterGroup(step.filter)}
                    aria-current={current ? 'step' : undefined}
                    className={`w-full h-full rounded-[14px] border px-3 py-2.5 text-right transition-colors ${
                      current
                        ? 'border-primary bg-primary/[0.06] shadow-[0_2px_10px_rgba(26,46,16,0.08)]'
                        : step.done
                          ? 'border-green-500/25 bg-white'
                          : 'border-primary/12 bg-white'
                    } hover:bg-primary/[0.04]`}
                  >
                    <span className="flex items-center gap-2">
                      <span className={`inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[11.5px] font-black ${
                        step.done ? 'bg-green-600 text-white' : current ? 'bg-primary text-white' : 'bg-primary/10 text-primary-dark'
                      }`}
                      >
                        {step.done ? <FaCheck className="text-[10px]" aria-hidden="true" /> : index + 1}
                      </span>
                      <span className="text-[12.5px] font-extrabold text-text-dark">{step.title}</span>
                    </span>
                    <span className="mt-1 block text-[11.5px] font-semibold text-text-light">{step.value}</span>
                    {current ? <span className="mt-0.5 block text-[11px] font-bold text-primary-dark">أنت هنا</span> : null}
                  </button>
                </li>
              )
            })}
          </ol>

          <section className="bg-white border border-primary/12 rounded-[16px] p-4 mb-5 shadow-[0_2px_10px_rgba(26,46,16,0.05)]">
            <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
              <div>
                <h3 className="text-[15px] font-black text-text-dark">مواد الفصل</h3>
                <p className="text-[12.5px] text-text-light mt-1">
                  {semesterName ? `${semesterName} ${yearName ?? ''}` : ''}{selectedProgram?.program_name ? ` — ${selectedProgram.program_name}` : ''}
                </p>
              </div>
              <div className="flex flex-wrap gap-2">
                <button
                  type="button"
                  className="px-3 py-2 border border-primary/25 text-primary-dark rounded-[10px] text-[12.5px] font-bold hover:bg-primary/5 disabled:opacity-40"
                  disabled={!canManageLocal || Boolean(busyIds.bulk)}
                  onClick={() => setAddLevel({ academic_level_id: null, level_name: 'كل المستويات' })}
                >
                  <FaPlus className="inline-block ms-1 text-[10px]" aria-hidden="true" />
                  إضافة مادة
                </button>
                <button
                  type="button"
                  className="px-3 py-2 border border-primary/25 text-primary-dark rounded-[10px] text-[12.5px] font-bold hover:bg-primary/5 disabled:opacity-40"
                  disabled={!canManageLocal || Boolean(busyIds.bulk)}
                  onClick={applyAdvisoryPlanClick}
                >
                  إضافة الخطة الإرشادية
                </button>
                {draftIds.length > 0 ? (
                  <button
                    type="button"
                    className="px-3 py-2 border border-primary/20 rounded-[10px] text-[12.5px] font-bold text-text-gray hover:bg-primary/5 disabled:opacity-40"
                    disabled={Boolean(busyIds.bulk)}
                    onClick={() => setConfirm({ type: 'clear-draft', key: 'clear-draft' })}
                  >
                    تفريغ غير المحفوظ
                  </button>
                ) : null}
              </div>
            </div>

            {actualTermRows.length > 0 ? (
              <div className="mt-4 flex flex-wrap gap-1.5" role="group" aria-label="تصفية المواد حسب الحالة">
                {ROW_GROUPS.filter(group => group.key === 'all' || counts[group.key] > 0).map(group => (
                  <button
                    key={group.key}
                    type="button"
                    aria-pressed={filterGroup === group.key}
                    onClick={() => setFilterGroup(group.key)}
                    className={`rounded-full border px-3 py-1 text-[12px] font-bold ${
                      filterGroup === group.key
                        ? 'border-primary bg-primary text-white'
                        : 'border-primary/20 bg-white text-text-dark hover:bg-primary/5'
                    }`}
                  >
                    {group.label} ({counts[group.key]})
                  </button>
                ))}
              </div>
            ) : null}

            {actualTermRows.length === 0 ? (
              <div className="py-8 text-center">
                <p className="text-[13.5px] font-bold text-text-dark">لم تُختر أي مادة لهذا الفصل بعد.</p>
                <p className="mt-1 text-[12.5px] text-text-light">ابدأ بـ«إضافة الخطة الإرشادية» لإضافة مواد هذا الفصل دفعة واحدة، أو «إضافة مادة».</p>
              </div>
            ) : visibleRows.length === 0 ? (
              <p className="py-6 text-center text-[13px] text-text-light">لا توجد مواد بهذه الحالة.</p>
            ) : (
              <>
                <div className="mt-3 hidden overflow-x-auto md:block">
                  <table className="w-full text-right text-[13px]">
                    <thead>
                      <tr className="text-[11.5px] text-text-light border-b border-primary/10">
                        <th className="py-2 font-bold">المادة</th>
                        <th className="py-2 font-bold">النوع</th>
                        <th className="py-2 font-bold">الحالة</th>
                        <th className="py-2 font-bold">المدرسون</th>
                        <th className="py-2 font-bold">الخطوة التالية</th>
                      </tr>
                    </thead>
                    <tbody>
                      {visibleRows.map(row => {
                        const view = rowView(row)
                        return (
                          <Fragment key={row.program_course_id}>
                            <tr className="border-b border-primary/8 align-top">
                              <td className="py-2.5 pe-3">{renderCourseName(row, view)}</td>
                              <td className="py-2.5 pe-2">{row.course_type === 'mandatory' ? 'إجباري' : 'اختياري'}</td>
                              <td className="py-2.5 pe-2 max-w-[260px]">{renderRowStatus(view)}</td>
                              <td className="py-2.5 pe-2 text-[12px] text-text-dark">{renderTeachers(view)}</td>
                              <td className="py-2.5">{renderRowActions(row, view)}</td>
                            </tr>
                            {view.expanded ? (
                              <tr className="border-b border-primary/8 bg-primary/[0.02]">
                                <td colSpan={5} className="p-3">{courseCard(row)}</td>
                              </tr>
                            ) : null}
                          </Fragment>
                        )
                      })}
                    </tbody>
                  </table>
                </div>

                <ul className="mt-3 space-y-3 md:hidden">
                  {visibleRows.map(row => {
                    const view = rowView(row)
                    return (
                      <li key={row.program_course_id} className="rounded-[14px] border border-primary/12 px-3.5 py-3">
                        <div className="flex items-start justify-between gap-2">
                          <div className="min-w-0">{renderCourseName(row, view)}</div>
                          <span className="shrink-0 text-[11.5px] font-bold text-text-light">{row.course_type === 'mandatory' ? 'إجباري' : 'اختياري'}</span>
                        </div>
                        <div className="mt-2">{renderRowStatus(view)}</div>
                        <div className="mt-2 text-[12px] text-text-dark">{renderTeachers(view)}</div>
                        <div className="mt-3">{renderRowActions(row, view)}</div>
                        {view.expanded ? <div className="mt-3">{courseCard(row)}</div> : null}
                      </li>
                    )
                  })}
                </ul>
              </>
            )}

            {removedTermRows.length > 0 ? (
              <details className="mt-4 rounded-[12px] border border-primary/12 bg-primary/[0.03] px-3.5 py-2.5">
                <summary className="cursor-pointer text-[13px] font-bold text-text-dark">
                  مواد أُزيلت من التجهيز ({removedTermRows.length})
                </summary>
                <p className="mt-2 text-[12px] text-text-light">
                  لا تظهر في الجدول ولا تُرسل للاعتماد العلمي. يمكنك إرجاع أي منها إلى التجهيز.
                </p>
                <ul className="mt-2 space-y-1.5">
                  {removedTermRows.map(row => (
                    <li key={row.program_course_id} className="flex items-center justify-between gap-3 text-[13px]">
                      <span>
                        <span className="font-mono font-black text-primary-dark">{displayValue(row.course?.course_code)}</span>
                        {' — '}
                        <span className="font-bold text-text-dark">{displayValue(row.course?.course_name)}</span>
                      </span>
                      {canManageLocal ? (
                        <button
                          type="button"
                          className="shrink-0 px-3 py-1.5 border border-primary/20 rounded-[10px] text-[12px] font-bold text-primary-dark hover:bg-primary/5 disabled:opacity-40"
                          disabled={Boolean(busyIds.bulk) || Boolean(busyIds[`off-${row.offering.course_offering_id}`])}
                          onClick={() => { void updateGovernanceSelection(row, true) }}
                        >
                          إرجاع إلى التجهيز
                        </button>
                      ) : null}
                    </li>
                  ))}
                </ul>
              </details>
            ) : null}

            {actualTermRows.length > 0 ? (
              <div className="mt-4 flex flex-col gap-2 border-t border-primary/10 pt-4 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-[12.5px] text-text-light">{primaryHint}</p>
                <button
                  type="button"
                  className="inline-flex items-center justify-center gap-2 px-4 py-2 bg-primary text-white rounded-[10px] text-[13px] font-bold hover:enabled:bg-primary-dark disabled:opacity-40"
                  disabled={!canManageLocal || Boolean(busyIds.bulk) || catalogRefreshRequired || (primaryAction.kind === 'send' && sendableCount === 0)}
                  onClick={() => (primaryAction.kind === 'save' ? savePreparation() : setSendPlan(nextSendPlan))}
                >
                  {busyIds.bulk ? <FaSpinner className="animate-spin text-[12px]" aria-hidden="true" /> : primaryAction.kind === 'send' ? <FaPaperPlane className="text-[12px]" aria-hidden="true" /> : null}
                  {busyIds.bulk ? 'جاري التنفيذ' : primaryAction.label}
                </button>
              </div>
            ) : null}
          </section>

          <details className="mb-5 rounded-[16px] border border-primary/12 bg-white px-4 py-3 shadow-[0_2px_10px_rgba(26,46,16,0.05)]">
            <summary className="cursor-pointer text-[14px] font-extrabold text-text-dark">
              الخطة الدراسية الإرشادية حسب المستوى
            </summary>
            <p className="mt-1 text-[12.5px] text-text-light">
              للاطلاع وإضافة المواد. المستويات والفصول هنا تنظيم للخطة فقط، ولا تحدد إمكانية طرح المادة في الفصل المختار.
            </p>
            {levels.length === 0 ? (
              <p className="mt-3 text-[13.5px] text-text-light text-center py-6">
                لا توجد مواد في خطة هذا البرنامج.
              </p>
            ) : (
              <div className="mt-3 space-y-4">
                {levels.map(level => (
                  <section
                    key={level.academic_level_id ?? level.level_name}
                    className="border border-primary/12 rounded-[16px] overflow-hidden"
                  >
                    <div className="flex items-center justify-between px-4 py-3 bg-primary/[0.05] border-b border-primary/10">
                      <h3 className="text-[14px] font-extrabold text-text-dark">{level.level_name}</h3>
                      <span className="text-[11px] font-bold text-text-light bg-white px-2 py-0.5 rounded-full">
                        {(level.courses ?? []).length} مادة في الخطة
                      </span>
                    </div>
                    <div className="p-4 space-y-3">
                      {(level.courses ?? []).length === 0 ? (
                        <p className="text-[13px] text-text-light">لا توجد مواد في هذا المستوى الإرشادي.</p>
                      ) : (
                        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
                          {(level.courses ?? []).map(row => (
                            <AdvisoryCourseCard
                              key={row.program_course_id}
                              row={row}
                              selectedSemesterId={semesterId}
                              selected={Boolean(row.offering) || draftIds.some(id => Number(id) === Number(row.program_course_id))}
                            />
                          ))}
                        </div>
                      )}
                      <button
                        type="button"
                        className="inline-flex items-center gap-1.5 px-3 py-2 border border-primary/20 rounded-[10px] text-[12.5px] font-bold text-primary-dark hover:bg-primary/5"
                        onClick={() => setAddLevel(level)}
                      >
                        <FaPlus className="text-[10px]" aria-hidden="true" />
                        إضافة مادة من هذا المستوى
                      </button>
                    </div>
                  </section>
                ))}
              </div>
            )}
          </details>
        </>
      )}

      {sendPlan ? (
        <DeanConfirmDialog
          title="تأكيد الإرسال للاعتماد"
          warning="راجع ما سيحدث لكل مادة. لا تُفتح أي مادة للتسجيل قبل اعتمادها."
          confirmLabel={`إرسال (${sendPlan.submit.length + sendPlan.exception.length})`}
          confirmTone="primary"
          busy={Boolean(busyIds.bulk)}
          disabled={sendPlan.submit.length + sendPlan.exception.length === 0}
          onCancel={() => { if (!busyIds.bulk) setSendPlan(null) }}
          onConfirm={() => { void sendAllToVicePresident(sendPlan) }}
        >
          <div className="space-y-3 text-[13px] text-text-dark">
            {[
              ['تُرسل إلى النائب العلمي', sendPlan.submit.map(item => ({ row: item }))],
              ['تُرسل كطلب فتح استثنائي للنائبين العلمي والإداري (إجبارية بلا مدرس)', sendPlan.exception.map(item => ({ row: item }))],
              ['لن تُرسل الآن', sendPlan.skipped],
            ].filter(([, items]) => items.length > 0).map(([title, items]) => (
              <div key={title}>
                <p className="font-bold">{title} ({items.length})</p>
                <ul className="mt-1 space-y-0.5 text-[12.5px]">
                  {items.map(({ row, reason }) => (
                    <li key={row.program_course_id}>
                      <span className="font-mono font-black text-primary-dark">{displayValue(row.course?.course_code)}</span>
                      {' — '}{displayValue(row.course?.course_name)}
                      {reason ? <span className="text-text-light"> · {reason}</span> : null}
                    </li>
                  ))}
                </ul>
              </div>
            ))}
          </div>
        </DeanConfirmDialog>
      ) : null}

      {assignOfferingId ? (
        <TeacherAssignmentManagerModal
          mode="manage"
          profileTeacher={null}
          offeringId={assignOfferingId}
          onClose={() => setAssignOfferingId(null)}
          onSaved={() => { void afterAssignmentSaved() }}
          onUnauthorized={goToLogin}
        />
      ) : null}

      {addLevel && (
        <AddCourseDialog
          level={addLevel}
          levels={levels}
          draftIds={draftIds}
          selectedSemesterId={semesterId}
          failuresByCourse={failuresForCurrentProgram}
          onAdd={addCourseToDraft}
          onClose={() => setAddLevel(null)}
        />
      )}

      {removalRow ? (
        <DeanConfirmDialog
          title="إزالة المادة من التجهيز"
          warning="لن تظهر المادة في جدول التجهيز ولن تُرسل للاعتماد العلمي. لا يُحذف شيء، ويمكنك إرجاعها لاحقًا من قسم «مواد أُزيلت من التجهيز»."
          confirmLabel="إزالة من التجهيز"
          confirmTone="primary"
          busy={Boolean(busyIds[`off-${removalRow.offering?.course_offering_id}`])}
          onCancel={() => setRemovalRow(null)}
          onConfirm={() => {
            const row = removalRow
            setRemovalRow(null)
            void updateGovernanceSelection(row, false)
          }}
        >
          <p className="text-[13px] text-text-dark">
            <span className="font-mono font-black text-primary-dark">{displayValue(removalRow.course?.course_code)}</span>
            {' — '}
            <span className="font-bold">{displayValue(removalRow.course?.course_name)}</span>
          </p>
        </DeanConfirmDialog>
      ) : null}

      {failuresDialogRow ? (
        <DeanPreviousFailuresDialog
          course={failuresDialogRow.course}
          failures={failuresForCurrentProgram[String(failuresDialogRow.course?.course_id)]}
          onClose={() => setFailuresDialogRow(null)}
        />
      ) : null}

      {timetableEditor ? (
        <DeanTimetableDialog
          offeringId={timetableEditor.course_offering_id}
          schedule={timetableEditor.official_timetable}
          onClose={() => setTimetableEditor(null)}
          onSaved={async description => {
            const offeringId = timetableEditor.course_offering_id
            applySavedTimetable(offeringId, description)
            setTimetableEditor(null)
            try {
              await reloadCatalog()
              showNotice('تم حفظ الجدول الأسبوعي الرسمي وإعادة تحميل بيانات الطرح.')
            } catch {
              setCatalogRefreshRequired(true)
              showNotice('تم حفظ الجدول الأسبوعي، لكن تعذرت إعادة تحميل بيانات الطرح. استخدم إعادة تحميل الحالة.', 'warning')
            }
          }}
        />
      ) : null}

      {confirm && (
        <DeanConfirmDialog
          title={
            confirm.type === 'clear-draft'
              ? 'تفريغ التجهيز'
              : confirm.type === 'exception' || confirm.type === 'exception-resubmit'
                  ? 'طلب فتح استثنائي'
                  : 'طلب إغلاق التسجيل'
          }
          warning={
            confirm.type === 'clear-draft'
              ? CLEAR_DRAFT_WARNING
              : confirm.type === 'exception' || confirm.type === 'exception-resubmit'
                  ? 'لن تُفتح المادة من هذه الشاشة. يبقى الطرح مغلقًا إلى أن يوافق النائب العلمي والنائب الإداري معًا.'
                  : CLOSURE_REQUEST_WARNING
          }
          confirmLabel={
            confirm.type === 'clear-draft'
              ? 'تفريغ غير المحفوظ'
              : confirm.type === 'exception' || confirm.type === 'closure'
                  ? 'إرسال الطلب'
                  : confirm.type === 'exception-resubmit' || confirm.type === 'closure-resubmit'
                    ? 'إعادة الإرسال'
                    : 'إرسال الطلب'
          }
          confirmTone="primary"
          busy={confirmBusy}
          disabled={
            ((confirm.type === 'exception' || confirm.type === 'exception-resubmit') && !exceptionReason.trim())
            || ((confirm.type === 'closure' || confirm.type === 'closure-resubmit') && !closureReason.trim())
          }
          onCancel={() => { if (!confirmBusy) { setConfirm(null); setExceptionReason(''); setClosureReason('') } }}
          onConfirm={() => {
            if (confirm.type === 'clear-draft') {
              setDraftIds([])
              setPrepareErrors({})
              setConfirm(null)
              return
            }
            const row = confirm.row
            if (confirm.type === 'exception') {
              runException(
                confirm.key,
                () => apiRequest('/v1/dean/course-offering-exceptions', {
                  method: 'POST',
                  body: JSON.stringify({
                    course_offering_id: row.offering.course_offering_id,
                    reason: exceptionReason.trim(),
                  }),
                }),
                row.program_course_id,
                'تم إرسال طلب الفتح الاستثنائي. يبقى الطرح مغلقًا.',
              )
              return
            }
            if (confirm.type === 'exception-resubmit') {
              const requestId = row.offering.exceptional_opening_request?.course_offering_exception_request_id
              runException(
                confirm.key,
                () => apiRequest(`/v1/dean/course-offering-exceptions/${requestId}/resubmit`, {
                  method: 'POST',
                  body: JSON.stringify({
                    reason: exceptionReason.trim(),
                  }),
                }),
                row.program_course_id,
                'تم إعادة إرسال طلب الفتح الاستثنائي.',
              )
              return
            }
            if (confirm.type === 'closure') {
              runClosure(
                confirm.key,
                () => apiRequest('/v1/dean/course-offering-closures', {
                  method: 'POST',
                  body: JSON.stringify({
                    course_offering_id: row.offering.course_offering_id,
                    reason: closureReason.trim(),
                  }),
                }),
                row.offering.course_offering_id,
                CLOSURE_REQUEST_SUBMITTED,
              )
              return
            }
            if (confirm.type === 'closure-resubmit') {
              const requestId = closureByOffering[row.offering.course_offering_id]?.course_offering_closure_request_id
              runClosure(
                confirm.key,
                () => apiRequest(`/v1/dean/course-offering-closures/${requestId}/resubmit`, {
                  method: 'POST',
                  body: JSON.stringify({
                    reason: closureReason.trim(),
                  }),
                }),
                row.offering.course_offering_id,
                CLOSURE_REQUEST_SUBMITTED,
              )
            }
          }}
        >
          {confirm.row ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <InfoLine label="المادة" value={[confirm.row.course?.course_code, confirm.row.course?.course_name].filter(Boolean).join(' — ')} />
              <InfoLine label="البرنامج" value={selectedProgram?.program_name} />
              <InfoLine label="السنة الدراسية" value={yearName} />
              <InfoLine label="الفصل الفعلي للطرح" value={semesterName} />
              {(confirm.type === 'exception' || confirm.type === 'exception-resubmit') && (
                <label className="sm:col-span-2 flex flex-col gap-1.5">
                  <span className="text-[11px] text-text-light font-semibold">سبب الفتح الاستثنائي</span>
                  <textarea
                    className="w-full min-h-[96px] py-2.5 px-3 border-[1.5px] border-primary/20 rounded-[10px] text-[13px]"
                    value={exceptionReason}
                    onChange={event => setExceptionReason(event.target.value)}
                    required
                  />
                </label>
              )}
              {(confirm.type === 'closure' || confirm.type === 'closure-resubmit') && (
                <label className="sm:col-span-2 flex flex-col gap-1.5">
                  <span className="text-[11px] text-text-light font-semibold">سبب إغلاق التسجيل</span>
                  <textarea
                    className="w-full min-h-[96px] py-2.5 px-3 border-[1.5px] border-primary/20 rounded-[10px] text-[13px]"
                    value={closureReason}
                    onChange={event => setClosureReason(event.target.value)}
                    required
                  />
                </label>
              )}
            </div>
          ) : null}
        </DeanConfirmDialog>
      )}
    </div>
  )
}
