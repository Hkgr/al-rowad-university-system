import { apiRequest } from '../../../services/apiClient'

export async function loadStudentFormOptions(studentId, signal) {
  const query = studentId ? `?student_id=${encodeURIComponent(studentId)}` : ''
  const json = await apiRequest('/v1/students/form-options' + query, { signal })
  const data = json?.data
  if (json?.success !== true || !['programs', 'statuses', 'levels'].every(key => Array.isArray(data?.[key]))
    || (studentId && Number(data?.student_id) !== Number(studentId))) throw new Error('تعذرت قراءة خيارات نموذج الطالب كاملة.')
  return data
}

export function studentFormLoadError(error) {
  if (error.status === 403) return 'ليس لديك صلاحية تعديل هذا الطالب أو أن البيانات خارج نطاقك.'
  return 'تعذر تحميل البرامج وحالات الطلاب. أعد المحاولة.'
}
