import { getIdentity, hasAssignedPermission, hasRole } from '../../auth/auth'
import { apiRequest, API_BASE_URL } from '../../../services/apiClient'

// Intentionally does not use canAccess: its generic admin bypass is not appropriate.
export function canExtractStatusStatement(user = getIdentity()) {
  return hasRole('registration_officer', user) && hasAssignedPermission('students.view', user)
    && user?.access_scopes?.some(s => ['university', 'college', 'department', 'program'].includes(s.type) && Number(s.id) > 0)
}
export const statementFields = [
  ['first_name', 'اسم الطالب'], ['last_name', 'الكنية'], ['father_name', 'اسم الأب'], ['mother_name', 'اسم الأم'],
  ['birth_place', 'مكان الميلاد'], ['date_of_birth', 'تاريخ الميلاد'], ['study_level', 'السنة الدراسية'], ['semester', 'الفصل الدراسي'],
  ['college', 'الكلية'], ['department', 'القسم'], ['nationality', 'الجنسية'], ['passport_number', 'رقم الجواز'],
  ['national_id', 'الرقم الوطني'], ['student_number', 'الرقم الجامعي'], ['issue_number', 'رقم الإفادة'], ['issue_date', 'تاريخ الإفادة'],
]
export async function readStatement(studentId, signal) {
  const value = await apiRequest(`/v1/students/${studentId}/status-statement`, { signal })
  if (value?.success !== true || Number(value.data?.student_id) !== Number(studentId)
    || typeof value.data?.original_student_number !== 'string'
    || !statementFields.every(([key]) => typeof value.data?.fields?.[key] === 'string')) throw new Error('تعذرت مطابقة بيانات الإفادة مع الطالب.')
  return value.data
}
export async function exportStatement(studentId, fields, signal) {
  const token = localStorage.getItem('token') || localStorage.getItem('auth_token')
  const response = await fetch(`${API_BASE_URL}/v1/students/${studentId}/status-statement/pdf`, {
    method: 'POST', signal, headers: { Accept: 'application/pdf', 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: JSON.stringify(fields),
  })
  if (!response.ok) {
    const data = await response.json().catch(() => null)
    const error = new Error(data?.message || 'تعذر استخراج الملف. احتُفظ بمدخلاتك لإعادة المحاولة.')
    error.status = response.status; error.details = data?.errors || {}
    throw error
  }
  const blob = await response.blob()
  if (!response.headers.get('Content-Type')?.includes('application/pdf') || await blob.slice(0, 5).text() !== '%PDF-') throw new Error('لم يصل ملف PDF صالح. احتُفظ بمدخلاتك.')
  const encoded = /filename\*=UTF-8''([^;]+)/i.exec(response.headers.get('Content-Disposition') || '')
  if (!encoded) throw new Error('لم يصل اسم ملف الإفادة المعتمد.')
  return { blob, filename: decodeURIComponent(encoded[1]) }
}
