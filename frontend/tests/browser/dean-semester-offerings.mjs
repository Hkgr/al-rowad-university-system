// Browser render check of the dean's "طرح مواد الفصل" page (desktop + 390px mobile).
//
// SYNTHETIC: every API response is intercepted and served from the fixtures below; no backend runs.
// It checks presentation only (statuses, next actions, filters, send-confirmation plan, in-page teacher
// assignment, remembered selection, no horizontal overflow). The server still enforces every rule.
//
//   1. frontend: VITE_API_BASE_URL=http://mock.test/api npx vite --port 5199 --host 127.0.0.1
//   2. run:      PLAYWRIGHT_REQUIRE=/dir/with/node_modules/playwright-core/ node tests/browser/dean-semester-offerings.mjs
// playwright-core is intentionally not a project dependency; Chromium comes from the environment (CHROME=/path).
// Screenshots and report.json are written to DEAN_OFFERINGS_OUTPUT (default: a temp directory).
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { createRequire } from 'node:module'

const APP = process.env.DEAN_OFFERINGS_APP ?? 'http://127.0.0.1:5199'
const OUT = process.env.DEAN_OFFERINGS_OUTPUT ?? fs.mkdtempSync(path.join(os.tmpdir(), 'dean-offerings-'))
const require = createRequire(path.resolve(process.env.PLAYWRIGHT_REQUIRE ?? '.', 'package.json'))
const { chromium } = require('playwright-core')
fs.mkdirSync(OUT, { recursive: true })

const cov = (missing, names = {}) => ({
  components_defined: true,
  required_roles: ['theoretical', ...(names.practical !== undefined || missing.includes('practical') ? ['practical'] : [])],
  missing_roles: missing,
  complete: missing.length === 0,
  roles: {
    theoretical: { required: true, covered: !missing.includes('theoretical'), name: names.theoretical ?? null },
    practical: { required: true, covered: !missing.includes('practical'), name: names.practical ?? null },
  },
})
const gov = (status, extra = {}) => ({ status, is_selected: true, materialized_at: null, minimum_enrollment: null, return_note: null, ...extra })
const course = (id, code, name, hours = 3) => ({ course_id: id, course_code: code, course_name: name, credit_hours: hours })
const offering = (id, extra) => ({ course_offering_id: id, status: 'closed', pending_assignment_roles: [], exceptional_opening_request: null, official_timetable: null, ...extra })

const rows = [
  { program_course_id: 1, course_type: 'mandatory', course: course(101, 'CS101', 'برمجة 1'), offering: offering(11, { status: 'open', instructor_coverage: cov([], { theoretical: 'د. سامر العلي' }), semester_offering_governance: gov('approved', { materialized_at: '2026-11-20T10:00:00Z' }) }) },
  { program_course_id: 2, course_type: 'mandatory', course: course(102, 'CS102', 'رياضيات متقطعة'), offering: offering(12, { instructor_coverage: cov(['theoretical']), pending_assignment_roles: ['theoretical'], semester_offering_governance: gov('draft') }) },
  { program_course_id: 3, course_type: 'mandatory', course: course(103, 'CS103', 'فيزياء عامة'), offering: offering(13, { instructor_coverage: cov(['theoretical', 'practical']), semester_offering_governance: gov('draft') }) },
  { program_course_id: 4, course_type: 'mandatory', course: course(104, 'CS104', 'مدخل إلى الحاسوب'), offering: offering(14, { instructor_coverage: cov([], { theoretical: 'د. ليلى الحسن' }), semester_offering_governance: gov('returned', { return_note: 'السعة المقترحة أكبر من قدرة القاعة.' }) }) },
  { program_course_id: 5, course_type: 'mandatory', course: course(105, 'CS105', 'لغة عربية'), offering: offering(15, { instructor_coverage: cov([], { theoretical: 'أ. هدى مصطفى' }), semester_offering_governance: gov('submitted') }) },
  { program_course_id: 6, course_type: 'elective', course: course(201, 'CS201', 'تطوير الويب'), offering: offering(16, { instructor_coverage: cov([], { theoretical: 'د. رامي يوسف', practical: 'م. عمر ناصر' }), semester_offering_governance: gov('draft') }) },
  { program_course_id: 7, course_type: 'elective', course: course(202, 'CS202', 'الشبكات'), offering: offering(17, { instructor_coverage: cov(['theoretical']), semester_offering_governance: gov('draft') }) },
  { program_course_id: 8, course_type: 'mandatory', course: course(106, 'CS106', 'مهارات التواصل', 2), offering: null },
  { program_course_id: 9, course_type: 'elective', course: course(203, 'CS203', 'الذكاء الاصطناعي'), offering: null },
].map(row => ({ ...row, academic_level_id: 1, recommended_semester_id: 1, requirement_classification: null }))

const catalog = {
  levels: [
    { academic_level_id: 1, level_name: 'السنة الأولى', courses: rows.slice(0, 5).concat(rows.slice(7, 8)) },
    { academic_level_id: 2, level_name: 'السنة الثانية', courses: rows.slice(5, 7).concat(rows.slice(8)) },
  ],
  plan_options: [{ academic_plan_version_id: 1, label: 'خطة 2024', status: 'approved' }],
  academic_plan_version_id: 1,
  summary: {},
  college: { college_name: 'كلية الهندسة المعلوماتية' },
  academic_year: { academic_year_id: 1, year_name: '2026-2027' },
  semester: { semester_id: 1, semester_code: 'first', semester_name: 'الفصل الأول' },
}
const boot = {
  filter_options: {
    academic_years: [{ academic_year_id: 1, year_name: '2026-2027', is_current: true }],
    semesters: [{ semester_id: 1, semester_code: 'first', semester_name: 'الفصل الأول' }, { semester_id: 2, semester_code: 'second', semester_name: 'الفصل الثاني' }],
    departments: [{ department_id: 1, department_name: 'هندسة المعلوماتية' }],
    academic_programs: [{ academic_program_id: 1, department_id: 1, program_name: 'هندسة البرمجيات' }],
  },
  college: catalog.college,
}
const events = [
  { event_type: { event_type_code: 'course_registration' }, semester: { semester_id: 1 }, starts_at: '2026-12-10T06:00:00Z', ends_at: '2026-12-20T20:00:00Z', cancelled: false },
  { event_type: { event_type_code: 'study_period' }, semester: { semester_id: 1 }, starts_at: '2026-12-21T06:00:00Z', ends_at: '2027-03-30T20:00:00Z', cancelled: false },
]

const unknown = new Set()
function respond(url) {
  const u = new URL(url)
  const p = u.pathname.replace(/^\/api/, '')
  if (p === '/user') return identity
  if (p === '/v1/dean/registration-offerings') return u.searchParams.get('academic_program_id') ? catalog : boot
  if (p === '/v1/dean/registration-offerings/previous-failures') return { courses: [{ course_id: 103, students_count: 4 }] }
  if (p === '/v1/dean/registration-offerings/minimum-enrollment') return { data: [] }
  if (p === '/v1/dean/course-offering-closures') return { data: [] }
  if (p === '/v1/academic-calendar/events') return events
  if (p === '/v1/teaching-staff/assignment-instructors') return { data: [{ faculty_member_id: 1, full_name: 'د. سامر العلي' }, { faculty_member_id: 2, full_name: 'د. ليلى الحسن' }], meta: { last_page: 1 } }
  if (p.startsWith('/v1/teaching-staff/assignment-offerings/')) return { course_offering_id: 13, course: course(103, 'CS103', 'فيزياء عامة'), components: { theoretical: { required: true }, practical: { required: true } } }
  unknown.add(p)
  return []
}

const identity = {
  user_id: 9, full_name: 'عميد تجريبي', employee_id: 9, roles: ['dean'],
  permissions: [
    'course_offerings.semester_governance.view', 'course_offerings.semester_governance.manage',
    'course_offerings.exceptional_open.request', 'course_offerings.closure.request',
    'teaching_assignments.manage', 'teaching_staff.manage', 'registration_requests.review',
  ],
  access_scopes: [{ type: 'college', id: 1 }],
}

const browser = await chromium.launch({ executablePath: process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe' })
const consoleErrors = []
async function page(viewport) {
  const context = await browser.newContext({ viewport, locale: 'ar' })
  await context.addInitScript(user => {
    localStorage.setItem('token', 'synthetic')
    localStorage.setItem('user', JSON.stringify(user))
  }, identity)
  await context.route('http://mock.test/**', route => route.fulfill({
    status: 200, contentType: 'application/json',
    headers: { 'access-control-allow-origin': '*' },
    body: JSON.stringify({ success: true, message: 'ok', data: respond(route.request().url()) }),
  }))
  const tab = await context.newPage()
  tab.on('console', msg => { if (msg.type() === 'error') consoleErrors.push(msg.text()) })
  tab.on('pageerror', err => consoleErrors.push(String(err)))
  await tab.goto(`${APP}/dean/registration-offerings`, { waitUntil: 'networkidle' })
  try {
    await tab.getByText('مواد الفصل', { exact: true }).waitFor({ timeout: 15000 })
  } catch (error) {
    await tab.screenshot({ path: path.join(OUT, 'debug.png'), fullPage: true })
    console.log('URL', tab.url())
    console.log('TEXT', (await tab.locator('body').innerText()).slice(0, 1500))
    console.log('ERRORS', consoleErrors.slice(0, 10).join(' | '), [...unknown])
    throw error
  }
  return tab
}

const desktop = await page({ width: 1440, height: 1000 })
await desktop.screenshot({ path: path.join(OUT, '1-desktop.png'), fullPage: true })
const text = await desktop.locator('main, body').first().innerText()
const report = {
  selectedAutomatically: await desktop.locator('select').evaluateAll(list => list.map(s => s.value)),
  hasStepper: text.includes('أنت هنا'),
  bannerUpcoming: text.includes('يبدأ تسجيل الطلاب'),
  rowLabels: await desktop.locator('tbody tr td:nth-child(3) span:first-child').allInnerTexts(),
  actions: await desktop.locator('tbody tr td:nth-child(5) button').allInnerTexts(),
  primary: await desktop.getByRole('button', { name: /حفظ المواد غير المحفوظة|إرسال للاعتماد العلمي/ }).first().innerText(),
}

await desktop.getByRole('button', { name: /ينقصها مدرس/ }).click()
report.filteredRows = await desktop.locator('tbody tr').count()
await desktop.screenshot({ path: path.join(OUT, '2-filter-teachers.png'), fullPage: false })
await desktop.getByRole('button', { name: 'كلّف مدرسًا' }).first().click()
await desktop.waitForTimeout(800)
report.modalOpened = await desktop.locator('[role="dialog"], .fixed').count() > 0
await desktop.screenshot({ path: path.join(OUT, '3-assign-modal.png') })
await desktop.keyboard.press('Escape')
await desktop.reload({ waitUntil: 'networkidle' })
await desktop.getByText('مواد الفصل', { exact: true }).waitFor()
report.restoredSelection = await desktop.locator('select').evaluateAll(list => list.map(s => s.value))

// Send-confirmation dialog: only offered once nothing is unsaved, so drop the unsaved rows.
catalog.levels[0].courses = catalog.levels[0].courses.filter(row => row.offering)
catalog.levels[1].courses = catalog.levels[1].courses.filter(row => row.offering)
await desktop.reload({ waitUntil: 'networkidle' })
await desktop.getByText('مواد الفصل', { exact: true }).waitFor()
report.primaryAfterSave = await desktop.getByRole('button', { name: /إرسال للاعتماد العلمي/ }).first().innerText()
await desktop.getByRole('button', { name: /إرسال للاعتماد العلمي/ }).first().click()
await desktop.getByText('تأكيد الإرسال للاعتماد').waitFor()
report.sendDialog = await desktop.locator('text=تأكيد الإرسال للاعتماد').locator('xpath=ancestor::div[contains(@class,"fixed")][1]').innerText().catch(() => '')
await desktop.screenshot({ path: path.join(OUT, '4-send-dialog.png') })

const mobile = await page({ width: 390, height: 844 })
await mobile.screenshot({ path: path.join(OUT, '5-mobile.png'), fullPage: true })
report.mobileOverflowX = await mobile.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)

report.unknownApiPaths = [...unknown]
report.consoleErrors = consoleErrors.filter(line => !line.includes('favicon'))
fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2))
console.log(JSON.stringify(report, null, 2))
await browser.close()
