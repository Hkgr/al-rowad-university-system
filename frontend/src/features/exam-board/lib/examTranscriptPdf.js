import { escapeHtml, exportPagedHtmlToPdf, PDF_PAGE_CONFIGS } from '../../../utils/pdfExport'
import { PdfPaginationError } from '../../../utils/pdfPagination'
import { isReviewedEquivalence, resultSymbol } from '../../academic-record/lib/resultSymbols'
import { arabicMarkWords, displayNumber, examFormPairs, examLevelLabel, examSemesterLabel, examTermSummary, EXAM_TRANSCRIPT_TEMPLATE, paperDate } from './examTranscriptModel'

const PAGE = Object.freeze({ ...PDF_PAGE_CONFIGS.portrait, layoutScale: 2, marginMm: 0, footerHeightMm: 4, footerGapMm: 7 })
const ASSETS = ['/exam-transcript/wave.png', '/exam-transcript/university.png', '/exam-transcript/letterhead.png']
const CSS = `<style>
.exam-transcript{width:58.6%;margin:0 auto;font-family:"Simplified Arabic","Times New Roman",Cairo,serif;font-size:12px;line-height:1.15;color:#000;direction:rtl;font-weight:700}
.exam-transcript *{box-sizing:border-box}
.exam-transcript table{width:100%;table-layout:fixed;border-collapse:separate;border-spacing:0;border:1px solid #111;margin:0;color:#000}
.exam-transcript th,.exam-transcript td{border:0;border-left:1px solid #111;border-bottom:1px solid #111;padding:0 1px;vertical-align:middle;text-align:center;overflow-wrap:anywhere}
.exam-transcript tr>:last-child{border-left:0}
.exam-transcript tbody:last-child>tr:last-child>*,.exam-transcript tfoot>tr:last-child>*{border-bottom:0}
.exam-transcript bdi{unicode-bidi:isolate}
.exam-transcript .exam-head{position:relative;height:98px;margin-bottom:6px;border-bottom:1px solid #a9d18e}
.exam-transcript .exam-head img{position:absolute;max-width:none;display:block;top:0}
.exam-transcript .exam-head h1{position:absolute;top:24px;width:100%;font-size:30px;font-weight:700;margin:0;text-align:center}
.exam-transcript .exam-head .wave-left{left:.52%;width:28.8%;height:75%;transform:scaleX(-1)}
.exam-transcript .exam-head .wave-right{right:0;width:27.44%;height:67%}
.exam-transcript .exam-head .university{left:0;width:15.36%;height:100%}
.exam-transcript .exam-head .letterhead{right:.93%;top:-6.7%;width:17.08%;height:110%}
.exam-transcript .exam-intro{border:1px solid #111;border-bottom:0;padding:3px 4px;font-size:13px;min-height:31px;display:flex;align-items:center;text-align:right}
.exam-transcript .exam-identity th,.exam-transcript .exam-averages td,.exam-transcript .exam-summary-label,.exam-transcript .exam-legend th{background:#c6e0b4}
.exam-transcript .exam-identity td{height:31px;font-size:12px}
.exam-transcript .exam-fit{position:relative;overflow:hidden}
.exam-transcript .exam-fit .exam-scaled{position:absolute;top:0;right:0;transform-origin:top right;transform:scale(var(--sheet-scale))}
.exam-transcript .exam-pair{display:grid;grid-template-columns:48.74fr 50.88fr;gap:.38%;align-items:start}
.exam-transcript .exam-pair-aligned{align-items:stretch}
.exam-transcript .exam-pair>div>table{border-top:0}
.exam-transcript .exam-pair-aligned>div>table{height:100%}
.exam-transcript .exam-term-title th,.exam-transcript .exam-term-columns th{background:#e2efda;font-size:12px;height:23px}
.exam-transcript .exam-course td{font-size:12px;height:23px}
.exam-transcript .exam-summary .exam-averages td{font-size:12px;height:24px}
.exam-transcript .exam-summary-cell,.exam-transcript .exam-averages-cell{padding:0!important}
.exam-transcript .exam-summary{border:0;font-size:11.5px}
.exam-transcript .exam-summary td{height:22px}
.exam-transcript .exam-first-year .exam-term-title th,.exam-transcript .exam-first-year .exam-term-columns th,
.exam-transcript .exam-first-year .exam-course td,.exam-transcript .exam-first-year .exam-averages td,
.exam-transcript .exam-first-year .exam-summary td{height:41px;font-size:13px}
.exam-transcript .exam-request{border:1px solid #111;border-top:0;padding:5px 4px;font-size:18px;text-align:right;overflow-wrap:anywhere}
.exam-transcript .exam-keys{display:grid;grid-template-columns:62% 38%}
.exam-transcript .exam-legend{border-top:0;font-size:9px;line-height:1.18}
.exam-transcript .exam-legend:first-child td{font-family:"Times New Roman",serif;font-size:9px}
.exam-transcript .exam-legend td,.exam-transcript .exam-legend th{padding:1px 0;height:28px}
.exam-transcript .exam-note{min-height:36px;border:1px solid #111;border-top:0;color:#f00;text-align:right;padding:6px 4px;font-size:18px}
.exam-transcript .exam-signatures{display:grid;grid-template-columns:22% 25% 31% 22%;text-align:center;font-size:11px;line-height:1.85}
.exam-transcript .exam-signatures div:first-child{text-align:right;padding-right:2%}
.exam-transcript .exam-signatures span{display:block;font-size:13px}
</style>`

const text = item => escapeHtml(item, '')
const ltr = item => '<bdi dir="ltr">' + text(item) + '</bdi>'
const columns = widths => '<colgroup>' + widths.map(width => '<col style="width:' + width + '%">').join('') + '</colgroup>'

function heading(student, identity) {
  const gender = { male: 'ذكر', female: 'أنثى' }[identity.gender] ?? identity.gender
  const [wave, logo, ministry] = ASSETS
  return `<header class="exam-head">
      <img class="wave-right" src="${wave}" alt=""><img class="wave-left" src="${wave}" alt="">
      <img class="university" src="${logo}" alt="جامعة الرواد للعلوم والتقانة">
      <img class="letterhead" src="${ministry}" alt="الجمهورية العربية السورية، وزارة التعليم العالي والبحث العلمي، جامعة الرواد للعلوم والتقانة، مسارات حضارية ورؤية مستدامة">
      <h1>كشف درجات</h1></header>
    <div class="exam-intro">ندرج فيما يلي كشفاً بدرجات المقررات التي درسها الطالب/ة المذكورة بياناته/ا في هذه الوثيقة وذلك في السنوات التي قضاها في :</div>
    <table class="exam-identity">${columns([9.8, 11, 8, 11.7, 14.8, 8.6, 6, 12.2, 17.9])}<tbody>
      <tr><th>الكلية</th><td colspan="4">${text(student.college?.college_name)}</td><th>القسم</th><td colspan="3">${text(student.department?.department_name)}</td></tr>
      <tr><th>الاسم والكنية</th><td>${text(student.full_name)}</td><th>اسم الأب</th><td>${text(identity.father_name)}</td><th>اسم الأم</th><td colspan="2">${text(identity.mother_name)}</td><th>الجنس</th><td>${text(gender)}</td></tr>
      <tr><th>الرقم الجامعي</th><td>${ltr(student.student_number)}</td><th>تاريخ الولادة</th><td>${ltr(paperDate(identity.date_of_birth))}</td><th>مكان الولادة</th><td colspan="2">${text(identity.place_of_birth)}</td><th>الجنسية</th><td>${text(identity.nationality)}</td></tr>
    </tbody></table>`
}

function courseRow(course, rowId) {
  const symbol = resultSymbol(course)
  const mark = ['I', 'W'].includes(symbol) ? null : course.final_mark
  const points = ['I', 'W'].includes(symbol) ? null : course.grade_points
  return '<tr class="exam-course" data-exam-course-id="' + text(rowId) + '">'
    + '<td>' + ltr(course.course_code) + '</td>'
    + '<td class="exam-course-name">' + text(course.course_name) + (isReviewedEquivalence(course) ? ' (معادلة)' : '') + '</td>'
    + '<td>' + ltr(displayNumber(course.credit_hours)) + '</td>'
    + '<td>' + ltr(displayNumber(mark)) + '</td>'
    + '<td>' + ltr(displayNumber(points)) + '</td>'
    + '<td>' + ltr(symbol === '—' ? '' : symbol) + '</td>'
    + '<td>' + text(arabicMarkWords(mark)) + '</td></tr>'
}

function termTable(term, minimumRows) {
  if (!term) return ''
  const courses = Array.isArray(term.courses) ? term.courses : []
  const title = [examLevelLabel(term), examSemesterLabel(term.semester)].filter(Boolean).join(' ')
  const key = String(term.display_year_key ?? term.academic_year?.academic_year_id ?? term.level_order) + '-' + String(term.semester?.semester_id ?? term.semester?.semester_order)
  const blankRow = '<tr class="exam-course" aria-hidden="true">' + '<td>&nbsp;</td>'.repeat(7) + '</tr>'
  const left = Number(term.semester?.semester_order) === 2
  const summary = examTermSummary(term).map(cells => '<tr>' + cells.map((cell, index) => {
    if (index % 2) return '<td>' + ltr(cell) + '</td>'
    return '<td class="exam-summary-label">' + (index === 4 ? ltr(cell + ' :') : text(cell) + ' :') + '</td>'
  }).join('') + '</tr>').join('')
  const rows = courses.map((course, index) => courseRow(course, course.registration_id ?? key + '-' + index)).join('')
    + blankRow.repeat(Math.max(0, minimumRows - courses.length))
  return '<table data-exam-term="' + text(key) + '">' + columns(left ? [13, 29, 14, 10, 10, 7, 17] : [14, 29, 17, 8, 9, 6, 17]) + '<thead>'
    + '<tr class="exam-term-title"><th colspan="4">' + text(title) + ' العام الدراسي</th><th colspan="3">' + ltr(term.academic_year?.year_name) + '</th></tr>'
    + '<tr class="exam-term-columns"><th rowspan="2">رمز المقرر</th><th rowspan="2">اسم المقرر</th><th rowspan="2">الساعات<br>المعتمدة</th><th colspan="4">معلومات الدرجة</th></tr>'
    + '<tr class="exam-term-columns"><th>رقماً</th><th>نقطي</th><th>حرفي</th><th>كتابة</th></tr></thead><tbody>' + rows + '</tbody>'
    + '<tfoot><tr><td class="exam-summary-cell" colspan="7"><table class="exam-summary">'
    + columns(left ? [21, 9, 26, 10, 17, 17] : [20, 9, 30, 9, 15, 17])
    + '<tbody>' + summary + '</tbody></table></td></tr>'
    + '<tr><td class="exam-averages-cell" colspan="7"><table class="exam-summary">'
    + columns(left ? [21, 21, 41, 17] : [20, 23, 34, 23])
    + '<tbody><tr class="exam-averages"><td>المعدل الفصلي</td><td>' + ltr(displayNumber(term.term_gpa, 2))
    + '</td><td>المعدل التراكمي</td><td>' + ltr(displayNumber(term.cumulative_gpa, 2))
    + '</td></tr></tbody></table></td></tr></tfoot></table>'
}

function pairHtml(columns, align, firstYear) {
  return '<div class="exam-pair' + (firstYear ? ' exam-first-year' : '') + (align ? ' exam-pair-aligned' : '') + '"><div>' + columns[0] + '</div><div>' + columns[1] + '</div></div>'
}

function ending(scale, request) {
  // Same legend as the form, with thresholds and points from the official scale.
  const bands = [...scale.bands, scale.failure]
  const numeric = bands.map((band, index) => ltr(band.minimum + '≤X' + (index ? '<' + bands[index - 1].minimum : '≤100')))
  const statusRows = [
    ['W', 'IP', 'Z', 'I', 'AU', 'TC', 'F'],
    ['انسحاب / سحب بعذر', 'مستمر', 'محروم / محظور', 'غير مكتمل', 'مستمع', 'مقرر مكافئ', 'راسب'],
    ['Withdraw', 'In-Progress', 'Denial', 'In-Complete', 'Audit', 'Transfer Credit', 'Failed'],
  ]
  const gradeRows = [numeric, bands.map(band => ltr(band.letter)), bands.map(band => ltr(displayNumber(band.points, 2)))]
  const rowLabels = ['المكافئ المئوي', 'المكافئ الحرفي', 'المكافئ النقطي']
  return '<div class="exam-request">أعطي/ت الطالب/ة هذا الكشف بموجب الطلب المقدم إلى شؤون الطلاب رقم : / &nbsp;'
    + ltr(request.number) + '&nbsp; / &nbsp; تاريخ : &nbsp;' + ltr(paperDate(request.date)) + ' م</div>'
    + '<div class="exam-keys"><table class="exam-legend"><tbody>'
    + gradeRows.map((cells, index) => '<tr><th style="width:13%">' + rowLabels[index] + '</th>' + cells.map(cell => '<td>' + cell + '</td>').join('') + '</tr>').join('')
    + '</tbody></table><table class="exam-legend">' + columns([11, 15, 11, 13, 12, 7, 21, 10]) + '<tbody>'
    + statusRows.map((cells, index) => '<tr>' + (index === 0 ? '<th>رمز الحالة</th>' : index === 1 ? '<th rowspan="2">بيان الرمز</th>' : '') + cells.map(cell => '<td>' + (index === 1 ? text(cell) : ltr(cell)) + '</td>').join('') + '</tr>').join('')
    + '</tbody></table></div><div class="exam-note">ملاحظة : أي شطب أو حك أو تعديل في هذا الكشف يلغيه</div>'
    + '<div class="exam-signatures"><div>المسجل<span>أ. هيام ضاهر</span></div><div>المدقق<span>أ.عاصم دياب</span></div><div>رئيس دائرة الامتحانات<span>أ. بشار الشبلي</span></div><div>رئيس الجامعة</div></div>'
}

function wrapped(html) {
  return '<div class="exam-transcript" dir="rtl">' + CSS + html + '</div>'
}

function renderPairs(pairs, compact) {
  let year = 0
  return pairs.map(pair => {
    const regular = pair.some(term => [1, 2].includes(Number(term?.semester?.semester_order)))
    if (regular) year++
    const courses = Math.max(...pair.map(term => term?.courses?.length ?? 0))
    if (compact && !courses) return ''
    const slots = regular ? (year <= 2 ? 9 : 8) : 6
    const lines = compact ? courses : Math.max(slots, courses)
    return pairHtml(pair.map(term => termTable(term, lines)), pair.every(Boolean), !compact && regular && year === 1)
  }).join('')
}

// Excel fits the form to one A4 sheet. Reserve the identity, request, legend and
// signatures at their original size. Shrink only the tables, never the row set.
export function fitExamTables({ terms, availableHeight, measure }) {
  if (!terms.length) return '<p style="text-align:center;padding:20px">لا توجد بيانات دراسية</p>'
  const pairs = examFormPairs(terms)
  const full = renderPairs(pairs, false)
  if (measure(wrapped(full)) <= availableHeight) return full
  const compact = renderPairs(pairs, true)
  const height = measure(wrapped(compact))
  if (height <= availableHeight) return compact

  // Expand before scaling so columns still occupy the full form width. Measure
  // reflow at the new width, including long names, decimals and Arabic words.
  const table = scale => `<div class="exam-scaled" style="width:${100 / scale}%">${compact}</div>`
  let low = 0
  let high = 1
  let fittedHeight
  for (let step = 0; step < 12; step++) {
    const scale = (low + high) / 2
    const scaledHeight = Math.ceil(measure(wrapped(table(scale))) * scale)
    if (scaledHeight <= availableHeight) {
      low = scale
      fittedHeight = scaledHeight
    } else high = scale
  }
  if (!low) throw new PdfPaginationError('exam_sheet_too_tall', 'Cannot fit the full transcript on A4.')
  return `<div class="exam-fit" style="height:${fittedHeight}px;--sheet-scale:${low}">${table(low)}</div>`
}

export async function exportExamBoardTranscriptPdf({ academicRecord, request = {} }) {
  const presentation = academicRecord?.exam_export
  if (presentation?.template !== EXAM_TRANSCRIPT_TEMPLATE || !Array.isArray(presentation.guide_terms) || !Array.isArray(presentation.grade_scale?.bands)) {
    throw new Error('exam_transcript_snapshot_missing')
  }
  // Explicitly load the local Arabic font before the first layout measurement.
  await document.fonts?.load('400 10px Cairo', 'كشف درجات')
  await document.fonts?.load('800 12px Cairo', 'كشف درجات')
  const student = academicRecord.student ?? {}
  const top = heading(student, presentation.identity ?? {})
  const bottom = ending(presentation.grade_scale, request)
  const filename = 'exam-transcript-' + String(student.student_number || 'student').replace(/[^A-Za-z0-9._-]+/g, '-') + '.pdf'
  return exportPagedHtmlToPdf({
    filename,
    pageConfig: PAGE,
    requiredImages: ASSETS,
    preparePages: ({ measure, contentHeightPx }) => {
      const topHeight = measure(wrapped(top))
      const bottomHeight = measure(wrapped(bottom))
      const availableHeight = contentHeightPx - topHeight - bottomHeight - 8
      if (availableHeight <= 0) throw new PdfPaginationError('pdf_atomic_block_too_tall', 'The exam transcript identity cannot fit on one page.')
      const body = fitExamTables({ terms: presentation.guide_terms, availableHeight, measure })
      return [wrapped(top + '<main>' + body + '</main>' + bottom)]
    },
    footerHtml: ({ pageNumber }) => '<div style="font:12px serif;color:#111;text-align:center">' + pageNumber + '</div>',
  })
}
