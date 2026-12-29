import assert from 'node:assert/strict'
import test from 'node:test'
import { arabicMarkWords, examFormPairs, examLevelLabel, paperDate, displayNumber, examSemesterLabel, examTermSummary, pairExamTerms } from '../src/features/exam-board/lib/examTranscriptModel.js'

test('known semesters have Arabic paper headings without inventing historical levels or dates', () => {
  assert.equal(examSemesterLabel({ semester_order: 1, semester_name: 'First Semester' }), 'الفصل الأول')
  assert.equal(examSemesterLabel({ semester_order: 2, semester_name: 'Second Semester' }), 'الفصل الثاني')
  assert.equal(examSemesterLabel({ semester_order: 3 }), 'الفصل الصيفي')
  assert.equal(examSemesterLabel({ semester_order: 7, semester_name: 'فصل خاص' }), 'فصل خاص')
  assert.equal(examSemesterLabel(null), '')
})

test('workbook-style totals present official weighted points and denominators without client arithmetic', () => {
  assert.deepEqual(examTermSummary({ included_credit_hours: 3, cumulative_included_credit_hours: 5, term_grade_points: 12,
    cumulative_grade_points: 15, term_gpa: 4, cumulative_gpa: 3, courses: [{ grade_points: 999, credit_hours: 999 }] }), [
    ['الساعات المعتمدة', '3', 'مجموع الساعات المعتمدة', '5', 'GPA', '4.00'],
    ['النقاط المكتسبة', '12.00', 'مجموع النقاط المكتسبة', '15.00', 'CGPA', '3.00'],
  ])
  const zero = examTermSummary({ included_credit_hours: 3, cumulative_included_credit_hours: 3,
    term_grade_points: 0, cumulative_grade_points: 0, term_gpa: 0, cumulative_gpa: 0 })
  assert.equal(zero[1][1], '0.00')
  assert.equal(zero[1][5], '0.00')
  const missing = examTermSummary({})
  assert.equal(missing[1][1], '')
  assert.equal(missing[1][5], '')
})

test('Arabic marks preserve zero, decimal digits and missing values without inventing results', () => {
  assert.equal(arabicMarkWords(0), 'صفر')
  assert.equal(arabicMarkWords(98), 'ثمانية وتسعون')
  assert.equal(arabicMarkWords(100), 'مائة')
  assert.equal(arabicMarkWords('87.50'), 'سبعة وثمانون فاصلة خمسة')
  assert.equal(arabicMarkWords('50.05'), 'خمسون فاصلة صفر خمسة')
  assert.equal(arabicMarkWords('٩٨'), 'ثمانية وتسعون')
  for (const missing of [null, undefined, '', 'W', 'NaN', -1, 101]) assert.equal(arabicMarkWords(missing), '')
  assert.equal(displayNumber(0, 2), '0.00')
  assert.equal(displayNumber(null, 2), '')
})

test('semester one is on the right, semester two on the left, summer and all additional years survive', () => {
  const terms = []
  for (let year = 1; year <= 7; year += 1) {
    for (const semester of [1, 2, 3]) terms.push({
      academic_year: { academic_year_id: year },
      semester: { semester_order: semester },
      courses: [{ registration_id: year * 10 + semester }],
    })
  }
  const pairs = pairExamTerms(terms)
  assert.equal(pairs.length, 14)
  assert.equal(pairs[0][0], terms[0])
  assert.equal(pairs[0][1], terms[1])
  assert.equal(pairs[1][0], terms[2])
  assert.equal(pairs[1][1], null)
  assert.deepEqual(pairs.flat().filter(Boolean), terms)
  assert.equal(terms[0].historical_academic_level, undefined)
})

test('a lone second semester retains its left column and unknown years are not merged', () => {
  const second = { academic_year: { academic_year_id: 3 }, semester: { semester_order: 2 } }
  assert.deepEqual(pairExamTerms([second]), [[null, second]])
  const unknown = [{ semester: {} }, { semester: {} }]
  assert.deepEqual(pairExamTerms(unknown), [[unknown[0], null], [unknown[1], null]])
})

test('form reserves missing levels, pairs guide years without database IDs and never invents results', () => {
  const second = { display_year_key: '2024', level_order: 2, academic_year: { year_name: '2024-2025' }, semester: { semester_order: 2 }, courses: [{}] }
  const years = examFormPairs([second])
  assert.equal(years.length, 4)
  assert.equal(examLevelLabel(years[0][0]), 'المستوى الأول')
  assert.equal(years[1][1], second)
  assert.equal(years[1][0].academic_year.year_name, '2024-2025')
  assert.equal(years.flat().flatMap(term => term.courses).length, 1)
  assert.equal(years[3][0].term_gpa, undefined)
  assert.equal(arabicMarkWords(92), 'اثنتان وتسعون')
  assert.equal(paperDate('2026-11-08'), '08 / 11 / 2026')
  assert.deepEqual(examFormPairs([]), [])
})
