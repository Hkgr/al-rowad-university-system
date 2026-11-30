export const ADVISORY_NOTICE = {
  added(count) {
    return `تمت إضافة ${count} مادة من الخطة الإرشادية للفصل المحدد.`
  },
  addedWithExisting(added, alreadyPresent) {
    return `تمت إضافة ${added} مادة، و${alreadyPresent} مادة كانت موجودة مسبقًا في التجهيز.`
  },
  zeroMatch: 'لم يتم العثور على مواد مرتبطة بالفصل المحدد في الخطة الإرشادية.',
  missingMetadata: 'تعذّر قراءة الفصل الإرشادي من بيانات الخطة. أعد تحميل الصفحة أو تحقق من بيانات الخطة.',
}

export const CLEAR_DRAFT_WARNING = 'سيتم حذف المواد غير المحفوظة من التجهيز الحالي فقط.\nلن يتم حذف أي طرح محفوظ أو بيانات أكاديمية.'

export function uniqueProgramCourseIds(ids) {
  const seen = new Set()
  const result = []
  ;(ids ?? []).forEach(raw => {
    const id = Number(raw)
    if (!Number.isFinite(id) || id < 1 || seen.has(id)) return
    seen.add(id)
    result.push(id)
  })
  return result
}

export function flattenCatalogCourses(levels) {
  return (levels ?? []).flatMap(level => (level.courses ?? []).map(row => ({
    ...row,
    academic_level_id: row.academic_level_id ?? level.academic_level_id,
    academic_level_name: row.academic_level_name ?? level.level_name,
  })))
}

export function catalogCoursesForAdvisoryLevel(levels, academicLevelId = null) {
  const rows = flattenCatalogCourses(levels)
  if (academicLevelId == null || academicLevelId === '') return rows
  return rows.filter(row => Number(row.academic_level_id) === Number(academicLevelId))
}

export function advisoryLevelLabel(row) {
  const id = row?.advisory_plan?.academic_level_id ?? row?.academic_level_id
  if (id == null || id === '') return 'المستوى الإرشادي غير محدد'
  const name = row?.advisory_plan?.academic_level_name ?? row?.academic_level_name
  return name ? `المستوى الإرشادي: ${name}` : 'المستوى الإرشادي غير محدد'
}

export function advisorySemesterDiffers(row, selectedSemesterId) {
  const recommendedId = recommendedSemesterId(row)
  return selectedSemesterId != null
    && selectedSemesterId !== ''
    && recommendedId != null
    && recommendedId !== Number(selectedSemesterId)
}

export function recommendedSemesterId(row) {
  const value = row?.advisory_plan?.recommended_semester_id
  if (value == null || value === '') return null
  const id = Number(value)
  return Number.isFinite(id) ? id : null
}

export function hasAdvisorySemesterMetadata(rows) {
  return (rows ?? []).some(row => recommendedSemesterId(row) != null)
}

export function recommendedSemesterMatches(row, selectedSemesterId) {
  const recommendedId = recommendedSemesterId(row)
  if (recommendedId == null) return false
  if (selectedSemesterId == null || selectedSemesterId === '') return false
  return recommendedId === Number(selectedSemesterId)
}

export function advisorySemesterLabel(row, selectedSemesterId) {
  const recommendedId = recommendedSemesterId(row)
  if (recommendedId == null) return 'الفصل الإرشادي غير محدد'
  if (selectedSemesterId != null && selectedSemesterId !== '' && recommendedId === Number(selectedSemesterId)) {
    return 'موصى بها لهذا الفصل'
  }
  const name = row?.advisory_plan?.recommended_semester_name
  return name ? `إرشاديًا: ${name}` : 'إرشاديًا: فصل آخر'
}

export function advisoryPlanDraftIds(levels, selectedSemesterId) {
  return uniqueProgramCourseIds(
    flattenCatalogCourses(levels)
      .filter(row => recommendedSemesterMatches(row, selectedSemesterId))
      .map(row => row.program_course_id),
  )
}

export function preparationIds(levels, draftIds) {
  const existing = flattenCatalogCourses(levels)
    .filter(row => Boolean(row.offering))
    .map(row => row.program_course_id)
  return uniqueProgramCourseIds([...(existing ?? []), ...(draftIds ?? [])])
}

export function actualTermPreparationRows(levels, draftIds) {
  const draftSet = new Set(uniqueProgramCourseIds(draftIds))
  const rowsById = new Map()

  flattenCatalogCourses(levels).forEach(row => {
    const id = Number(row.program_course_id)
    if (!Number.isFinite(id) || id < 1 || (!row.offering && !draftSet.has(id))) return

    const current = rowsById.get(id)
    if (!current || (!current.offering && row.offering)) rowsById.set(id, row)
  })

  const stateRank = row => {
    if (row.offering?.status === 'open') return 0
    if (row.offering) return 1
    return 2
  }

  return [...rowsById.values()].sort((left, right) => (
    stateRank(left) - stateRank(right)
    || String(left.course?.course_code ?? '').localeCompare(String(right.course?.course_code ?? ''), 'ar')
    || Number(left.program_course_id) - Number(right.program_course_id)
  ))
}

export function isRegularMandatoryCourse(row, semesterCode) {
  return ['first', 'second'].includes(String(semesterCode ?? ''))
    && String(row?.course_type ?? '').toLowerCase() === 'mandatory'
}

export function requiresSemesterOfferingMinimum(row, semesterCode) {
  return String(semesterCode ?? '') === 'summer'
    || String(row?.course_type ?? '').toLowerCase() === 'elective'
}

export function governancePreparationIds(levels, draftIds, semesterCode) {
  const mandatory = flattenCatalogCourses(levels)
    .filter(row => isRegularMandatoryCourse(row, semesterCode))
    .map(row => row.program_course_id)

  return uniqueProgramCourseIds([...(draftIds ?? []), ...mandatory])
}

export function governanceSavePreview(levels, selectedIds) {
  const byId = new Map(flattenCatalogCourses(levels).map(row => [Number(row.program_course_id), row]))
  const selected = uniqueProgramCourseIds(selectedIds).map(id => byId.get(id)).filter(Boolean)

  return {
    total: selected.length,
    existing: selected.filter(row => Boolean(row.offering)).length,
    creating: selected.filter(row => !row.offering).length,
    programCourseIds: selected.map(row => Number(row.program_course_id)),
  }
}

export function governanceStatusLabel(status, materializedAt = null, offeringStatus = null) {
  if (status === 'approved') {
    if (materializedAt && offeringStatus === 'closed') return 'اعتماد مستهلك — الطرح مغلق'
    if (materializedAt && offeringStatus === 'open') return 'معتمد ومفتوح'
    return 'معتمد'
  }

  return ({
    draft: 'مسودة',
    submitted: 'مرسل للمراجعة العلمية',
    returned: 'معاد للتعديل',
  })[status] || 'غير مجهز'
}

export function governanceProposalEditable(governance) {
  return ['draft', 'returned'].includes(String(governance?.status ?? ''))
    && !governance?.materialized_at
}

// A saved (closed, not yet sent) offering the dean took out of preparation:
// its governance draft is deselected. It is hidden from the prepared list and
// can be put back from the "removed" section.
export function isRemovedFromPreparation(row) {
  const offering = row?.offering
  const governance = offering?.semester_offering_governance
  return Boolean(offering)
    && offering.status === 'closed'
    && governance?.is_selected === false
    && governanceProposalEditable(governance)
}

// The dean may take this row out of preparation: an unsaved local draft, or a
// saved offering whose draft was not sent yet. Mandatory courses of a regular
// semester must be offered and cannot be removed.
export function canRemoveFromPreparation(row, semesterCode) {
  if (isRegularMandatoryCourse(row, semesterCode)) return false
  const offering = row?.offering
  if (!offering) return true
  const governance = offering.semester_offering_governance
  return offering.status === 'closed'
    && governance?.is_selected === true
    && governanceProposalEditable(governance)
}

export function existingGovernanceMinimums(levels) {
  const result = {}
  flattenCatalogCourses(levels).forEach(row => {
    const value = row?.offering?.semester_offering_governance?.minimum_enrollment
    if (value != null) result[Number(row.program_course_id)] = String(value)
  })
  return result
}

export function applyAdvisoryPlan(currentIds, levels, selectedSemesterId) {
  const rows = flattenCatalogCourses(levels)
  if (rows.length > 0 && !hasAdvisorySemesterMetadata(rows)) {
    return {
      draftIds: uniqueProgramCourseIds(currentIds),
      kind: 'missing-metadata',
      added: 0,
      alreadyPresent: 0,
      matched: 0,
      notice: ADVISORY_NOTICE.missingMetadata,
    }
  }

  const matchedIds = advisoryPlanDraftIds(levels, selectedSemesterId)
  const matchedCount = matchedIds.length
  if (matchedCount === 0) {
    return {
      draftIds: uniqueProgramCourseIds(currentIds),
      kind: 'zero-match',
      added: 0,
      alreadyPresent: 0,
      matched: 0,
      notice: ADVISORY_NOTICE.zeroMatch,
    }
  }

  const visible = new Set(preparationIds(levels, currentIds))
  const alreadyPresent = matchedIds.filter(id => visible.has(id)).length
  const added = matchedCount - alreadyPresent
  const draftIds = uniqueProgramCourseIds([...(currentIds ?? []), ...matchedIds])
  const notice = alreadyPresent > 0
    ? ADVISORY_NOTICE.addedWithExisting(added, alreadyPresent)
    : ADVISORY_NOTICE.added(added)

  return {
    draftIds,
    kind: 'added',
    added,
    alreadyPresent,
    matched: matchedCount,
    notice,
  }
}

export function plannerRowsForLevel(level, draftIds) {
  const draftSet = new Set((draftIds ?? []).map(Number))
  return (level?.courses ?? []).filter(row => (
    Boolean(row.offering) || draftSet.has(Number(row.program_course_id))
  ))
}

export function coursesForAcademicLevel(levels, academicLevelId) {
  const level = (levels ?? []).find(item => Number(item.academic_level_id) === Number(academicLevelId))
  return level?.courses ?? []
}

export function matchesCourseSearch(row, query) {
  const needle = String(query ?? '').trim().toLowerCase()
  if (!needle) return true
  const code = String(row?.course?.course_code ?? '').toLowerCase()
  const name = String(row?.course?.course_name ?? '').toLowerCase()
  return code.includes(needle) || name.includes(needle)
}

export function savePreview(levels, draftIds) {
  const byId = new Map(flattenCatalogCourses(levels).map(row => [Number(row.program_course_id), row]))
  const selected = preparationIds(levels, draftIds)
    .map(id => byId.get(id))
    .filter(Boolean)
  return {
    total: selected.length,
    existing: selected.filter(row => Boolean(row.offering)).length,
    creating: selected.filter(row => !row.offering).length,
    programCourseIds: selected.map(row => Number(row.program_course_id)),
  }
}

export function clearUnsavedDraft(draftIds) {
  return []
}

export function rowsByAcademicLevel(levels, draftIds) {
  return (levels ?? []).map(level => ({
    academic_level_id: level.academic_level_id,
    level_name: level.level_name,
    curriculumCount: (level.courses ?? []).length,
    rows: plannerRowsForLevel(level, draftIds),
  }))
}

export const BULK_PREPARE_FULL_SUCCESS_PREFIX = 'تم حفظ تجهيز الفصل بنجاح.'

export const BULK_PREPARE_PARTIAL_KEEP_DRAFT = 'بقيت المواد غير المحفوظة في التجهيز لتتمكن من المحاولة مرة أخرى.'

export const BULK_PREPARE_REFRESH_WARNING = 'تم حفظ نتيجة التجهيز على الخادم، لكن تعذّر تحديث العرض.\nأعد تحميل الحالة لرؤية الحالة الحالية.'

export const SAFE_PREPARE_ERROR_LABELS = {
  prepare_failed: 'تعذّر تجهيز هذه المادة.',
  invalid_program_course: 'المادة غير صالحة في خطة البرنامج.',
  not_found: 'تعذّر العثور على المادة.',
  conflict: 'تعذّر تجهيز المادة بسبب تعارض في البيانات.',
}

export const CLOSURE_REQUEST_WARNING = 'سيتم إرسال طلب إغلاق التسجيل للمراجعة.\nيبقى التسجيل مفتوحًا حتى اكتمال الموافقات المطلوبة.'

export const CLOSURE_REQUEST_SUBMITTED = 'تم إرسال طلب إغلاق التسجيل للمراجعة.'

export function prepareErrorLabel(errorCode) {
  const code = String(errorCode ?? '').trim()
  if (!code || /sqlstate|errorinfo|uq_course_offering/i.test(code)) {
    return SAFE_PREPARE_ERROR_LABELS.prepare_failed
  }
  return SAFE_PREPARE_ERROR_LABELS[code] || SAFE_PREPARE_ERROR_LABELS.prepare_failed
}

export function applyBulkPrepareOutcome(result) {
  const items = Array.isArray(result?.items) ? result.items : []
  const failedItems = items.filter(item => item.result === 'failed')
  const failedIds = uniqueProgramCourseIds(failedItems.map(item => Number(item.program_course_id)))
  const created = Number(result?.created_count) || 0
  const existing = Number(result?.existing_count) || 0
  const failed = Number(result?.failed_count) || failedItems.length
  const prepareErrors = {}
  failedItems.forEach(item => {
    const id = Number(item.program_course_id)
    if (id) prepareErrors[id] = prepareErrorLabel(item.error_code)
  })

  if (failed === 0) {
    return {
      draftIds: [],
      tone: 'success',
      notice: `${BULK_PREPARE_FULL_SUCCESS_PREFIX} ${created} طروحات أُنشئت، ${existing} كانت محفوظة مسبقًا.`,
      prepareErrors: {},
    }
  }

  return {
    draftIds: failedIds,
    tone: 'warning',
    notice: `تم إنشاء ${created} طروحات، و${existing} كانت محفوظة مسبقًا، وتعذّر تجهيز ${failed} مواد.\n${BULK_PREPARE_PARTIAL_KEEP_DRAFT}`,
    prepareErrors,
  }
}

export async function executeBulkPreparationPhases({ mutate, refresh }) {
  let result

  try {
    result = await mutate()
  } catch (error) {
    return { kind: 'mutation-failed', error }
  }

  const outcome = applyBulkPrepareOutcome(result)

  try {
    await refresh()
  } catch (error) {
    return { kind: 'refresh-failed', outcome, error }
  }

  return { kind: 'refreshed', outcome }
}

export function pagedResourceRows(response) {
  const payload = response?.data
  if (Array.isArray(payload?.data)) return payload.data
  if (Array.isArray(payload)) return payload
  return []
}

export function currentWorkflowRequest(rows) {
  return (rows ?? []).find(row => row && row.status !== 'superseded') ?? null
}

export function canSubmitCurrentWorkflowRequest(request) {
  return !request || request.status === 'returned' || request.status === 'superseded'
}

export function openOfferingIds(levels) {
  return uniqueProgramCourseIds(
    flattenCatalogCourses(levels)
      .filter(row => row.offering?.status === 'open')
      .map(row => row.offering?.course_offering_id),
  )
}
