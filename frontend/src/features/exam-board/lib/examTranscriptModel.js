// Presentation only. Marks, credits, symbols and GPA come from the official API.
export const EXAM_TRANSCRIPT_TEMPLATE = 'exam-board-approved'

const UNITS = ['صفر', 'واحد', 'اثنتان', 'ثلاثة', 'أربعة', 'خمسة', 'ستة', 'سبعة', 'ثمانية', 'تسعة']
const TEENS = ['عشرة', 'أحد عشر', 'اثنا عشر', 'ثلاثة عشر', 'أربعة عشر', 'خمسة عشر', 'ستة عشر', 'سبعة عشر', 'ثمانية عشر', 'تسعة عشر']
const TENS = ['', '', 'عشرون', 'ثلاثون', 'أربعون', 'خمسون', 'ستون', 'سبعون', 'ثمانون', 'تسعون']

function wholeWords(number) {
  if (number === 100) return 'مائة'
  if (number < 10) return UNITS[number]
  if (number < 20) return TEENS[number - 10]
  return (number % 10 ? UNITS[number % 10] + ' و' : '') + TENS[Math.floor(number / 10)]
}

export function arabicMarkWords(mark) {
  if (mark === null || mark === undefined || mark === '') return ''
  const text = String(mark).trim().replace(/[٠-٩]/g, digit => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)))
  if (!/^\d{1,3}(?:\.\d+)?$/.test(text) || Number(text) > 100) return ''
  const [whole, decimal = ''] = text.split('.')
  const fraction = decimal.replace(/0+$/, '')
  return wholeWords(Number(whole)) + (fraction ? ' فاصلة ' + [...fraction].map(digit => UNITS[Number(digit)]).join(' ') : '')
}

export function displayNumber(value, decimals = null) {
  if (value === null || value === undefined || value === '') return ''
  if (typeof value === 'string' && value.trim() === '') return ''
  const number = Number(value)
  if (!Number.isFinite(number)) return ''
  return decimals === null ? String(number) : number.toFixed(decimals)
}

// Every total and denominator belongs to the same official backend projection.
// In particular, never sum displayed course rows to reconstruct a cumulative GPA.
export function examTermSummary(term) {
  return [
    ['الساعات المعتمدة', displayNumber(term.included_credit_hours), 'مجموع الساعات المعتمدة', displayNumber(term.cumulative_included_credit_hours), 'GPA', displayNumber(term.term_gpa, 2)],
    ['النقاط المكتسبة', displayNumber(term.term_grade_points, 2), 'مجموع النقاط المكتسبة', displayNumber(term.cumulative_grade_points, 2), 'CGPA', displayNumber(term.cumulative_gpa, 2)],
  ]
}

export function examSemesterLabel(semester) {
  return ({ 1: 'الفصل الأول', 2: 'الفصل الثاني', 3: 'الفصل الصيفي' })[semester?.semester_order]
    ?? semester?.semester_name ?? ''
}

// Paper years can precede the actual attempt or extend beyond the calendar.
// Only the backend determines placement and picks eligible attempts.
export function pairExamTerms(terms) {
  const years = new Map()
  terms.forEach((term, index) => {
    const key = term.display_year_key ?? term.academic_year?.academic_year_id ?? 'unknown-' + index
    if (!years.has(key)) years.set(key, [])
    years.get(key).push(term)
  })
  const pairs = []
  for (const year of years.values()) {
    const first = year.find(term => Number(term.semester?.semester_order) === 1)
    const second = year.find(term => Number(term.semester?.semester_order) === 2)
    if (first || second) pairs.push([first ?? null, second ?? null])
    const remaining = year.filter(term => term !== first && term !== second)
    for (let index = 0; index < remaining.length; index += 2) {
      pairs.push([remaining[index], remaining[index + 1] ?? null])
    }
  }
  return pairs
}

const levels = ['الأول', 'الثاني', 'الثالث', 'الرابع', 'الخامس', 'السادس', 'السابع', 'الثامن']

export function examLevelLabel(term) {
  const level = Number(term?.level_order)
  return level > 0 ? 'المستوى ' + (levels[level - 1] ?? level) : term?.historical_academic_level ?? ''
}

// Four two-column blocks are printed on the form. Empty slots are purely
// stationery: no invented marks, points, enrolments, years or running averages.
export function examFormPairs(terms) {
  const pairs = pairExamTerms(terms)
  if (!pairs.length) return pairs
  const blank = (level, semester, other) => ({
    level_order: level, semester: { semester_order: semester },
    academic_year: { year_name: other?.academic_year?.year_name }, courses: [],
  })
  const form = []
  let next = 1
  const fillThrough = last => {
    while (next <= Math.min(last, 4)) {
      form.push([blank(next, 1), blank(next, 2)])
      next++
    }
  }
  for (const pair of pairs) {
    const term = pair.find(Boolean)
    const regular = [1, 2].includes(Number(term.semester?.semester_order))
    const level = term.level_order
    if (level) fillThrough(level - 1)
    if (regular) {
      form.push([pair[0] ?? blank(level, 1, term), pair[1] ?? blank(level, 2, term)])
      next = Math.max(next, level ?? next) + 1
    } else form.push(pair)
  }
  fillThrough(4)
  return form
}

export function paperDate(value) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '')
  return match ? match[3] + ' / ' + match[2] + ' / ' + match[1] : value
}
