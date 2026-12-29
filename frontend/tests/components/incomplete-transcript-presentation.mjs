// Executes the real PDF HTML/pagination builder with a deterministic measurement adapter.
// This verifies semantic content/escaping only, NOT geometry, canvas, font rendering or a PDF download.
import assert from 'node:assert/strict'
import { after, test } from 'node:test'
import { createServer } from 'vite'
const server = await createServer({ mode: 'test', server: { middlewareMode: true, hmr: false }, appType: 'custom', plugins: [{
  name: 'semantic-pdf-engine', enforce: 'pre',
  resolveId(source) { if (source.endsWith('/utils/pdfExport')) return '\0semantic-pdf-engine' },
  load(id) {
    if (id !== '\0semantic-pdf-engine') return
    return `export const PDF_PAGE_CONFIGS = { portrait: {} }; export const escapeHtml = value => String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;'); export const exportPagedHtmlToPdf = options => ({ pages: options.preparePages({ measure: html => html.length / 80 + 10, contentHeightPx: 100000 }), options });`
  },
}] })
after(async () => server.close())
const { exportTranscriptPdf } = await server.ssrLoadModule('/src/features/academic-record/lib/transcriptPdf.js')

test('adopted aggregate transcript/PDF semantics use explicit coursework/final labels without inventing legacy parts or leaking provenance', async () => {
  const { historicalAssessmentText } = await server.ssrLoadModule('/src/features/academic-record/lib/resultSymbols.js')
  const course = { course_name: 'مقرر اصطناعي', course_code: 'SYN-AGG', credit_hours: 3, theoretical_mark: null, practical_mark: null, final_mark: 80,
    letter_grade: 'B', result_status: { status_code: 'passed' }, assessment_summary: { kind: 'historical-source-aggregates.v1', coursework_mark: 30, examination_mark: 50,
      provenance: 'PRIVATE_SOURCE_REFERENCE', reason: 'PRIVATE_INTERNAL_REASON' } }
  const text = historicalAssessmentText(course)
  assert.equal(text, 'أعمال الفصل: 30 / 40 · الامتحان النهائي: 50 / 60')
  assert.equal(historicalAssessmentText({}), '')
  assert.match(historicalAssessmentText({ assessment_summary: { kind: 'historical-source-aggregates.v1', coursework_mark: 0, examination_mark: 0 } }), /0 \/ 40/)
  const result = await exportTranscriptPdf({ academicRecord: { student: { full_name: 'طالب اصطناعي' }, transcript: { terms: [{ courses: [course] }] } } })
  const html = result.pages.join('')
  assert.ok(html.includes(text)); assert.match(html, />80<\/td>/); assert.match(html, />—<\/td>/)
  assert.ok(!/PRIVATE_SOURCE_REFERENCE|PRIVATE_INTERNAL_REASON/.test(html))
})
test('real shared builder preserves symbols, zero, missing marks, withdrawal and semantic hour labels without internal evidence', async () => {
  const courses = [
    { registration_id: 1, course_name: 'نشطة', course_code: 'SYN1', final_mark: null, letter_grade: 'I', result_status: { status_code: 'incomplete' }, result_lifecycle: { state: 'incomplete_active', case_id: 1 } },
    { registration_id: 2, course_name: 'انتهاء F', course_code: 'SYN2', final_mark: null, letter_grade: 'F', result_status: { status_code: 'failed' }, result_lifecycle: { state: 'incomplete_expired', case_id: 2 } },
    { registration_id: 3, course_name: 'انتهاء Z', course_code: 'SYN3', final_mark: 99, letter_grade: 'Z', result_status: { status_code: 'deprived' }, result_lifecycle: { state: 'incomplete_expired', case_id: 3 } },
    { registration_id: 4, course_name: 'صفر حقيقي', course_code: 'SYN4', final_mark: 0, letter_grade: 'F', result_status: { status_code: 'failed' } },
    { registration_id: 5, course_name: '<انسحاب>', course_code: 'SYN5', final_mark: null, result_status: { status_code: 'withdrawn' } },
  ].map(course => ({ ...course, reason: 'INTERNAL_REASON', requirements: 'INTERNAL_REQUIREMENTS', actor_user_id: 'INTERNAL_ACTOR', credit_hours: 3 }))
  const result = await exportTranscriptPdf({ academicRecord: { student: { full_name: 'طالب اصطناعي', student_number: 'SYN' }, transcript: { summary: { cgpa: 0, gpa_denominator_credit_hours: 9 }, terms: [{ academic_year: { year_name: '2026' }, semester: { semester_name: 'الأول' }, withdrawal_status: 'full_withdrawal', counts_towards_maximum_study_duration: true, courses }] } } })
  const html = result.pages.join('')
  for (const text of ['I نشطة موثقة', 'نتيجة انتهاء المهلة', 'انسحاب W', 'فصل منسحب بالكامل', 'ساعات مقام المعدل', 'ساعات السجل التاريخي', 'الختم الرسمي', 'لا يُعد وثيقة رسمية']) assert.ok(html.includes(text), text)
  assert.ok(html.includes('&lt;انسحاب&gt;')); assert.ok(!html.includes('<انسحاب>'))
  assert.match(html, />0<\/td>/); assert.match(html, />—<\/td>/)
  assert.ok(!/INTERNAL_REASON|INTERNAL_REQUIREMENTS|INTERNAL_ACTOR/.test(html))
})

test('reviewed equivalences keep their mark, symbol and points with no invented breakdown in either transcript', async () => {
  const { historicalAssessmentText } = await server.ssrLoadModule('/src/features/academic-record/lib/resultSymbols.js')
  const { fitExamTables } = await server.ssrLoadModule('/src/features/exam-board/lib/examTranscriptPdf.js')
  const course = { registration_id: 1, course_name: 'مقرر اصطناعي', course_code: 'SYN-EQ', credit_hours: 3,
    final_mark: 59, letter_grade: 'D+', grade_points: 1.75, result_status: { status_code: 'passed' },
    assessment_summary: { kind: 'shared-reviewed-equivalence.v1', coursework_mark: null, examination_mark: null, source: 'PRIVATE' } }
  assert.equal(historicalAssessmentText(course), 'معادلة')
  assert.equal(historicalAssessmentText({ ...course, assessment_summary: { kind: 'shared-examination-approved-outcome.v2' } }), '')
  const terms = [{ courses: [course] }]
  const ordinary = await exportTranscriptPdf({ academicRecord: { student: {}, transcript: { terms } } })
  const exam = fitExamTables({ terms, availableHeight: 100000, measure: () => 10 })
  for (const html of [ordinary.pages.join(''), exam]) {
    assert.match(html, /معادلة/)
    assert.match(html, />59</)
    assert.match(html, />D\+</)
    assert.doesNotMatch(html, /PRIVATE|أعمال الفصل:|الامتحان النهائي:/)
  }
  assert.match(exam, />1\.75</)
})

test('paired examination tables keep API order, fit the four-level form and drop empty rows before scaling', async () => {
  const { fitExamTables } = await server.ssrLoadModule('/src/features/exam-board/lib/examTranscriptPdf.js')
  const terms = [1, 2, 3].flatMap(year => [1, 2].map(semester => ({
    academic_year: { academic_year_id: year }, semester: { semester_order: semester, semester_id: semester },
    courses: ['Z', 'A'].map(code => ({ registration_id: code + year + semester, course_code: code })),
  })))
  const countRows = html => (html.match(/<tr class="exam-course"/g) ?? []).length
  const pages = fitExamTables({ terms, availableHeight: 1000, measure: countRows })
  assert.equal(countRows(pages), 2 * (9 + 9 + 8 + 8))
  assert.deepEqual([...pages.matchAll(/data-exam-course-id="([^"]+)"/g)].map(match => match[1]),
    terms.flatMap(term => term.courses.map(course => course.registration_id)))
  const compact = fitExamTables({ terms: terms.slice(0, 4), availableHeight: 34, measure: countRows })
  assert.equal(countRows(compact), 8)
  const scaled = fitExamTables({ terms, availableHeight: 6, measure: countRows })
  assert.match(scaled, /class="exam-fit"/)
  assert.equal(countRows(scaled), 12)
  const single = fitExamTables({ terms: [terms[1]], availableHeight: 1000, measure: countRows })
  assert.equal(countRows(single), 2 * (9 + 9 + 8 + 8))
  assert.equal(single.match(/data-exam-course-id=/g).length, 2)
})
