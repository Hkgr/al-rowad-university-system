// Actual React/router events with synthetic responses in the existing no-layout host.
import assert from 'node:assert/strict'
import { after, afterEach, test } from 'node:test'
import { createServer } from 'vite'
import { installNoLayoutDom, allNodes } from '../support/no-layout-dom.mjs'
const host = installNoLayoutDom()
Object.assign(host.window, { atob: globalThis.atob, btoa: globalThis.btoa })
const { act, createElement } = await import('react')
const { createRoot } = await import('react-dom/client')
const { createMemoryRouter, RouterProvider } = await import('react-router-dom')
process.env.VITE_API_BASE_URL = 'http://127.0.0.1:9/api'
const vite = await createServer({ mode: 'test', server: { middlewareMode: true, hmr: false }, appType: 'custom' })
const { default: Edit } = await vite.ssrLoadModule('/src/features/student-affairs/pages/EditStudentPage.jsx')
const { default: Add } = await vite.ssrLoadModule('/src/features/student-affairs/pages/AddStudentPage.jsx')
const student = { student_id: 11, student_number: 'SYN-11', first_name: 'طالب اصطناعي', last_name: 'تجريبي', place_of_birth: 'مكان ولادة اصطناعي', academic_program_id: 1, student_status_id: 1, current_academic_level_id: 2 }
const options = { programs: [{ academic_program_id: 1, program_name: 'برنامج اصطناعي' }], statuses: [{ student_status_id: 1, status_name: 'نشط' }, { student_status_id: 2, status_name: 'مجمد' }], levels: [{ academic_level_id: 37, level_name: 'الأولى' }, { academic_level_id: 5, level_name: 'الثانية' }] }
let root, router, container, requests, denyOptions, onRead
async function settle() { await act(async () => { await new Promise(resolve => setTimeout(resolve, 40)) }) }
async function mount(path, adding = false, denied = false, emptyLevels = false) {
  requests = []; denyOptions = denied; onRead = null
  localStorage.setItem('user', JSON.stringify({ roles: ['registration_officer'], permissions: ['students.view', 'students.manage'], access_scopes: [{ type: 'program', id: 1 }] }))
  globalThis.fetch = async (url, config = {}) => {
    requests.push({ url, ...config }); const u = new URL(url)
    assert.equal(u.hostname, '127.0.0.1')
    if (config.method === 'PUT' || config.method === 'POST') return { ok: true, json: async () => ({ success: true, data: { ...student, ...JSON.parse(config.body) } }) }
    if (onRead) { const result = await onRead(u); if (result) return result }
    if (u.pathname.endsWith('/form-options')) {
      if (denyOptions) return { ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) }
      return { ok: true, json: async () => ({ success: true, data: { ...options, levels: emptyLevels ? [] : options.levels, student_id: u.searchParams.get('student_id') ? 11 : null } }) }
    }
    if (u.pathname.endsWith('/students/11')) return { ok: true, json: async () => ({ success: true, data: student }) }
    throw new Error('Unexpected old generic lookup: ' + u.pathname)
  }
  container = document.createElement('div'); document.body.appendChild(container); root = createRoot(container)
  router = createMemoryRouter([{ path: adding ? path : path.replace('/11/', '/:id/'), element: createElement(adding ? Add : Edit) }], { initialEntries: [path] })
  await act(async () => root.render(createElement(RouterProvider, { router }))); await settle()
}
const node = id => allNodes(container).find(n => n.getAttribute?.('id') === id)
afterEach(async () => { if (root) await act(async () => root.unmount()); router?.dispose(); container?.parentNode?.removeChild(container); localStorage.clear(); root = null })
after(async () => { await vite.close() })
for (const path of ['/student-affairs/students/11/edit', '/vp/administrative/student-affairs/students/11/edit']) test('edit options and save omit academic level in ' + path, async () => {
  await mount(path)
  assert.ok(node('academic_program_id').textContent.includes('برنامج اصطناعي'))
  assert.ok(node('student_status_id').textContent.includes('مجمد'))
  assert.equal(node('current_academic_level_id'), undefined)
  assert.ok(requests.some(r => r.url.endsWith('/form-options?student_id=11')))
  const status = node('student_status_id')
  await act(async () => { Object.getOwnPropertyDescriptor(Object.getPrototypeOf(status), 'value').set.call(status, '2'); status.dispatchEvent(new host.Event('change')) })
  const form = allNodes(container).find(n => n.localName === 'form')
  await act(async () => form.dispatchEvent(new host.Event('submit'))); await settle()
  const payload = JSON.parse(requests.find(r => r.method === 'PUT').body)
  assert.equal(payload.student_status_id, '2')
  assert.ok(!Object.hasOwn(payload, 'current_academic_level_id'))
  assert.ok(!Object.hasOwn(payload, 'place_of_birth'), 'an unrelated edit must not overwrite birthplace')
})

for (const path of ['/student-affairs/students/11/edit', '/vp/administrative/student-affairs/students/11/edit']) test('birthplace loads and clears explicitly in ' + path, async () => {
  await mount(path)
  const field = node('place_of_birth')
  assert.equal(field.value, 'مكان ولادة اصطناعي')
  field.type = 'text'
  await act(async () => {
    Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, '')
    field.dispatchEvent(new host.Event('input'))
  })
  await act(async () => allNodes(container).find(n => n.localName === 'form').dispatchEvent(new host.Event('submit'))); await settle()
  assert.equal(JSON.parse(requests.find(r => r.method === 'PUT').body).place_of_birth, null)
})
test('add starts at the first configured level without a manual level selector', async () => {
  await mount('/student-affairs/students/add', true)
  assert.ok(!node('current_academic_level_id'))
  assert.ok(node('academic_program_id').textContent.includes('برنامج اصطناعي'))
  assert.ok(node('student_status_id').textContent.includes('مجمد'))
  await act(async () => {
    for (const [id, value] of Object.entries({ student_number: 'SYN-NEW', first_name: 'طالب', last_name: 'جديد', father_name: 'اختبار', national_id: 'SYN-ID', enrollment_date: '2026-11-09', academic_program_id: '1', student_status_id: '1' })) {
      const field = node(id)
      if (field.localName === 'input' && !field.type) field.type = 'text'
      Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value)
      field.dispatchEvent(new host.Event(field.localName === 'select' ? 'change' : 'input'))
    }
  })
  const form = allNodes(container).find(n => n.localName === 'form')
  await act(async () => form.dispatchEvent(new host.Event('submit'))); await settle()
  const creation = requests.find(r => r.method === 'POST')
  assert.ok(creation, 'student creation must succeed without choosing a level')
  const payload = JSON.parse(creation.body)
  assert.equal(payload.current_academic_level_id, 37)
  assert.equal(payload.academic_program_id, '1')
  assert.ok(container.textContent.includes('تمّت الإضافة بنجاح'))
})
test('add blocks creation and explains missing initial-level configuration', async () => {
  await mount('/student-affairs/students/add', true, false, true)
  assert.ok(!node('current_academic_level_id'))
  assert.ok(container.textContent.includes('لا توجد مرحلة دراسية أولية فعّالة'))
  const save = allNodes(container).find(n => n.localName === 'button' && n.textContent.includes('إضافة الطالب'))
  assert.ok(save?.disabled)
  assert.equal(requests.filter(r => r.method).length, 0)
})
test('a rejected options request is visible and retry loads choices without a write', async () => {
  await mount('/student-affairs/students/11/edit', false, true)
  assert.ok(container.textContent.includes('ليس لديك صلاحية'))
  const save = allNodes(container).find(n => n.localName === 'button' && n.textContent.includes('حفظ التعديلات'))
  assert.ok(save.disabled)
  denyOptions = false
  const retry = allNodes(container).find(n => n.localName === 'button' && n.textContent === 'إعادة المحاولة')
  await act(async () => retry.dispatchEvent(new host.Event('click'))); await settle()
  assert.ok(node('student_status_id').textContent.includes('مجمد'))
  assert.ok(!save.disabled)
  assert.equal(requests.filter(r => r.method).length, 0)
})

