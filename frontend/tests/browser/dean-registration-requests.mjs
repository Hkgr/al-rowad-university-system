// Browser render check of the dean's «طلبات تسجيل الطلاب» queue (desktop + 390px mobile).
//
// SYNTHETIC: every API response is intercepted and served from the fixtures below; no backend runs.
// It checks presentation only: pending badges per tab, one-line term summary, compact hours, urgent
// deadline, review/view buttons, pagination beyond the first page, and that switching tabs keeps
// the previous list on screen instead of blanking the page.
//
//   1. frontend: VITE_API_BASE_URL=http://mock.test/api npx vite --port 5199 --host 127.0.0.1
//   2. run:      PLAYWRIGHT_REQUIRE=/dir/with/node_modules/playwright-core/ node tests/browser/dean-registration-requests.mjs
// playwright-core is intentionally not a project dependency; Chromium comes from the environment (CHROME=/path).
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { createRequire } from 'node:module'

const APP = process.env.DEAN_REQUESTS_APP ?? 'http://127.0.0.1:5199'
const OUT = process.env.DEAN_REQUESTS_OUTPUT ?? fs.mkdtempSync(path.join(os.tmpdir(), 'dean-requests-'))
const require = createRequire(path.resolve(process.env.PLAYWRIGHT_REQUIRE ?? '.', 'package.json'))
const { chromium } = require('playwright-core')
fs.mkdirSync(OUT, { recursive: true })

const soon = new Date(Date.now() + 6 * 3_600_000).toISOString()
const later = new Date(Date.now() + 5 * 86_400_000).toISOString()
const calendar = endsAt => ({ phase: 'advisor_review', advisor_decision_open: true, advisor_approval_ends_at: endsAt })
const names = ['ليلى الحسن', 'سامر العلي', 'نور الدين خالد', 'هدى مصطفى', 'رامي يوسف']
const request = (i, extra = {}) => ({
  student_registration_request_id: 100 + i,
  status: 'submitted',
  submission_version: i === 2 ? 2 : 1,
  last_submitted_at: `2026-11-2${i} 09:3${i}:00`,
  student: { student_number: `20240${i}${i}`, full_name: names[i % names.length], program: { program_name: 'هندسة البرمجيات' } },
  academic_year: { year_name: '2026-2027' },
  semester: { semester_name: 'الفصل الأول' },
  registration_calendar: calendar(later),
  hours: { request_hours: 12 + i, projected_hours: 12 + i, max_allowed_hours: 18 },
  ...extra,
})
const page1 = [request(1), request(2), request(3, { hours: { request_hours: 21, projected_hours: 21, max_allowed_hours: 18 } }), request(4)]
const page2 = [request(5)]
const summary = { submitted: 5, returned: 1, approved: 12, expired: 0 }

let delayMs = 0
function respond(url) {
  const u = new URL(url)
  const p = u.pathname.replace(/^\/api/, '')
  if (p === '/user') return identity
  if (p === '/v1/academic-advising/registration-requests') {
    const status = u.searchParams.get('status')
    if (status !== 'submitted') return { summary, status, requests: [], meta: { current_page: 1, per_page: 50, total: 0, last_page: 1 } }
    const page = Number(u.searchParams.get('page') || 1)
    return { summary, status, requests: page === 2 ? page2 : page1, meta: { current_page: page, per_page: 4, total: 5, last_page: 2 } }
  }
  if (p === '/v1/academic-advising/registration-modifications') {
    const urgent = { student_registration_modification_request_id: 7, status: 'submitted', submission_version: 1, last_submitted_at: '2026-11-30 08:00:00', student: { student_number: '2024077', full_name: 'عمر ناصر', program: { program_name: 'هندسة البرمجيات' } }, academic_year: { year_name: '2026-2027' }, semester: { semester_name: 'الفصل الأول' }, registration_calendar: calendar(soon), hours: { change_hours: 3, projected_hours: 18, max_allowed_hours: 18 } }
    return { summary: { submitted: 2, returned: 0, approved: 0, expired: 0 }, requests: [urgent], meta: { current_page: 1, per_page: 50, total: 1, last_page: 1 } }
  }
  if (p === '/v1/academic-advising/registration-replacements') return { summary: { submitted: 0, returned: 0, approved: 0, expired: 0 }, requests: [], meta: { current_page: 1, per_page: 50, total: 0, last_page: 1 } }
  return []
}

const identity = { user_id: 9, full_name: 'عميد تجريبي', employee_id: 9, roles: ['dean'], permissions: ['registration_requests.review', 'registration.view'], access_scopes: [{ type: 'college', id: 1 }] }

const browser = await chromium.launch({ executablePath: process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe' })
const consoleErrors = []
async function open(viewport) {
  const context = await browser.newContext({ viewport, locale: 'ar' })
  await context.addInitScript(user => { localStorage.setItem('token', 'synthetic'); localStorage.setItem('user', JSON.stringify(user)) }, identity)
  await context.route('http://mock.test/**', async route => {
    if (delayMs) await new Promise(resolve => setTimeout(resolve, delayMs))
    await route.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify({ success: true, data: respond(route.request().url()) }) })
  })
  const tab = await context.newPage()
  tab.on('console', msg => { if (msg.type() === 'error') consoleErrors.push(msg.text()) })
  tab.on('pageerror', err => consoleErrors.push(String(err)))
  await tab.goto(`${APP}/dean/registration-requests`, { waitUntil: 'networkidle' })
  await tab.locator('button:visible', { hasText: 'مراجعة' }).first().waitFor({ timeout: 15000 })
  return tab
}

const report = {}
const desktop = await open({ width: 1440, height: 1000 })
await desktop.screenshot({ path: path.join(OUT, '1-desktop.png'), fullPage: true })
report.headers = await desktop.locator('thead th').allInnerTexts()
report.tabs = await desktop.getByRole('tab').allInnerTexts()
report.termBanner = await desktop.getByText('آخر موعد لقرار المرشد').count() > 0
report.overLimitShown = await desktop.getByText('الإجمالي 21 من 18').count() > 0
report.resubmission = await desktop.getByText('إعادة إرسال (المرة 2)').count() > 0

await desktop.getByRole('button', { name: /التالي/ }).click()
await desktop.getByText(names[0], { exact: true }).filter({ visible: true }).first().waitFor()
report.page2Rows = await desktop.locator('tbody tr').count()

delayMs = 1200
await desktop.getByRole('tab', { name: /طلبات تعديل التسجيل/ }).click()
await desktop.waitForTimeout(300)
report.rowsVisibleWhileLoading = await desktop.locator('tbody tr').count()
await desktop.screenshot({ path: path.join(OUT, '2-switching.png') })
await desktop.getByText('عمر ناصر').filter({ visible: true }).first().waitFor()
delayMs = 0
report.urgentDeadline = await desktop.getByText(/تنتهي خلال \d+ ساعة/).filter({ visible: true }).count() > 0
await desktop.screenshot({ path: path.join(OUT, '3-modifications.png'), fullPage: true })

await desktop.getByRole('tab', { name: /طلبات استبدال المقررات الملغاة/ }).click()
await desktop.getByText('لا توجد طلبات بانتظار مراجعتك').filter({ visible: true }).first().waitFor()
await desktop.screenshot({ path: path.join(OUT, '4-empty.png') })

const mobile = await open({ width: 390, height: 844 })
await mobile.screenshot({ path: path.join(OUT, '5-mobile.png'), fullPage: true })
report.mobilePageOverflowX = await mobile.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
report.mobileReviewButtonsVisible = await mobile.locator('button:visible', { hasText: 'مراجعة' }).count()
report.consoleErrors = consoleErrors.filter(line => !line.includes('DashboardLayout'))
fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2))
console.log(JSON.stringify(report, null, 2))
console.log('screenshots:', OUT)
await browser.close()
