// Actual React lifecycle/event tests in the existing no-layout host, not visual acceptance.
import assert from 'node:assert/strict'
import { after, afterEach, test } from 'node:test'
import { createServer } from 'vite'
import { installNoLayoutDom, allNodes } from '../support/no-layout-dom.mjs'
const host = installNoLayoutDom()
Object.assign(host.window, { atob: globalThis.atob, btoa: globalThis.btoa, confirm: () => true })
const { act, createElement, useCallback } = await import('react')
const { createRoot } = await import('react-dom/client')
const { createMemoryRouter, RouterProvider, useParams } = await import('react-router-dom')
process.env.VITE_API_BASE_URL = 'http://127.0.0.1:9/api'
const vite = await createServer({ mode: 'test', server: { middlewareMode: true, hmr: false }, appType: 'custom' })
const { default: Dialog } = await vite.ssrLoadModule('/src/features/student-affairs/components/StatusStatementDialog.jsx')
const lib = await vite.ssrLoadModule('/src/features/student-affairs/lib/statusStatement.js')
const actor = { roles: ['registration_officer'], permissions: ['students.view'], access_scopes: [{ type: 'program', id: 1 }] }
const fields = Object.fromEntries(lib.statementFields.map(([key]) => [key, key === 'first_name' ? 'طالب اصطناعي' : key === 'issue_number' ? 'SYN' : '']))
let root, router, container, requests, getResponse, postResponse, closed
function Page() { const { id } = useParams(); const close = useCallback(() => { closed++ }, []); return createElement(Dialog, { key: id, studentId: id, onClose: close }) }
async function settle() { await act(async () => { await new Promise(resolve => setTimeout(resolve, 35)) }) }
async function mount() {
  closed = 0; requests = []; getResponse = id => ({ student_id: Number(id), original_student_number: 'SYN-' + id, fields, hints: {} })
  postResponse = () => ({ ok: false, status: 422, json: async () => ({ errors: { issue_number: ['تحقق من الرقم'] } }) })
  globalThis.fetch = async (url, options = {}) => {
    requests.push({ url, ...options })
    if (options.method === 'POST') return postResponse()
    const id = /students\/(\d+)/.exec(url)[1]
    return { ok: true, json: async () => ({ success: true, data: await getResponse(id) }) }
  }
  localStorage.setItem('user', JSON.stringify(actor))
  container = document.createElement('div'); document.body.appendChild(container); root = createRoot(container)
  router = createMemoryRouter([{ path: '/students/:id', element: createElement(Page) }], { initialEntries: ['/students/11'] })
  await act(async () => root.render(createElement(RouterProvider, { router }))); await settle()
}
afterEach(async () => { if (root) await act(async () => root.unmount()); router?.dispose(); container?.parentNode?.removeChild(container); localStorage.clear(); root = null })
after(async () => { await vite.close() })
test('only the actual Student Affairs role with a permission and scope gets document UI (no admin bypass)', () => {
  assert.ok(lib.canExtractStatusStatement(actor))
  for (const role of ['exam_officer', 'student', 'university_owner', 'super_admin', 'vice_president_administrative']) assert.ok(!lib.canExtractStatusStatement({ ...actor, roles: [role] }))
  assert.ok(!lib.canExtractStatusStatement({ ...actor, permissions: [] }))
  assert.ok(!lib.canExtractStatusStatement({ ...actor, access_scopes: [] }))
  assert.ok(lib.canExtractStatusStatement({ ...actor, roles: ['exam_officer', 'registration_officer'] }))
})
test('read rejects mismatched student and partial data', async () => {
  await mount(); getResponse = () => ({ student_id: 12, fields })
  await assert.rejects(lib.readStatement(11), /مطابقة/)
  getResponse = () => ({ student_id: 11, original_student_number: 'SYN', fields: {} })
  await assert.rejects(lib.readStatement(11), /مطابقة/)
})
test('export failure preserves edits and a synchronous guard prevents duplicate submission', async () => {
  await mount()
  const input = allNodes(container).find(n => n.localName === 'input' && n.value === 'طالب اصطناعي')
  await act(async () => { Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value').set.call(input, 'اسم معدل'); input.dispatchEvent(new host.Event('input', { bubbles: true })) })
  let rejectPost; postResponse = () => new Promise(resolve => { rejectPost = resolve })
  const form = allNodes(container).find(n => n.localName === 'form')
  await act(async () => { form.dispatchEvent(new host.Event('submit')); form.dispatchEvent(new host.Event('submit')) })
  assert.equal(requests.filter(r => r.method === 'POST').length, 1)
  await act(async () => rejectPost({ ok: false, status: 422, json: async () => ({ errors: {} }) })); await settle()
  assert.equal(input.value, 'اسم معدل'); assert.ok(container.textContent.includes('بقيت تعديلات'))
  assert.equal(JSON.parse(requests.find(r => r.method === 'POST').body).first_name, 'اسم معدل')
})
test('switching students ignores the prior delayed response and clears prior edited fields', async () => {
  await mount(); let finish
  getResponse = id => id === '12' ? new Promise(resolve => { finish = resolve }) : ({ student_id: 13, original_student_number: 'SYN-13', fields: { ...fields, first_name: 'طالب آخر' } })
  await act(async () => router.navigate('/students/12')); await settle()
  await act(async () => router.navigate('/students/13')); await settle()
  await act(async () => finish({ student_id: 12, original_student_number: 'SYN-12', fields: { ...fields, first_name: 'استجابة متأخرة' } })); await settle()
  const values = allNodes(container).filter(n => n.localName === 'input').map(n => n.value)
  assert.ok(values.includes('طالب آخر')); assert.ok(!values.includes('استجابة متأخرة'))
  assert.equal(requests.filter(r => r.method === 'POST').length, 0)
})
