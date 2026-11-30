import assert from 'node:assert/strict'
import test from 'node:test'
import {
  canRemoveFromPreparation,
  isRemovedFromPreparation,
} from '../src/features/dean-dashboard/utils/deanOfferingPlanner.js'

const governance = overrides => ({ status: 'draft', is_selected: true, materialized_at: null, ...overrides })
const savedRow = (courseType, governanceOverrides = {}, offeringOverrides = {}) => ({
  program_course_id: 7,
  course_type: courseType,
  offering: { course_offering_id: 70, status: 'closed', semester_offering_governance: governance(governanceOverrides), ...offeringOverrides },
})

test('an unsaved elective draft and a saved, unsent elective can be removed; a regular mandatory course cannot', () => {
  assert.equal(canRemoveFromPreparation({ program_course_id: 1, course_type: 'elective' }, 'first'), true)
  assert.equal(canRemoveFromPreparation(savedRow('elective'), 'first'), true)
  assert.equal(canRemoveFromPreparation(savedRow('elective', { status: 'returned' }), 'second'), true)
  assert.equal(canRemoveFromPreparation(savedRow('mandatory'), 'first'), false)
  assert.equal(canRemoveFromPreparation({ program_course_id: 2, course_type: 'mandatory' }, 'second'), false)
  // In the summer term a mandatory course is optional, so it can be removed.
  assert.equal(canRemoveFromPreparation(savedRow('mandatory'), 'summer'), true)
})

test('sent, approved, open or legacy offerings are never removable', () => {
  assert.equal(canRemoveFromPreparation(savedRow('elective', { status: 'submitted' }), 'first'), false)
  assert.equal(canRemoveFromPreparation(savedRow('elective', { status: 'approved' }), 'first'), false)
  assert.equal(canRemoveFromPreparation(savedRow('elective', {}, { status: 'open' }), 'first'), false)
  assert.equal(canRemoveFromPreparation(savedRow('elective', {}, { semester_offering_governance: null }), 'first'), false)
  assert.equal(canRemoveFromPreparation(savedRow('elective', { is_selected: false }), 'first'), false, 'already removed')
})

test('only a deselected, unsent draft counts as removed from preparation', () => {
  assert.equal(isRemovedFromPreparation(savedRow('elective', { is_selected: false })), true)
  assert.equal(isRemovedFromPreparation(savedRow('elective', { is_selected: false, status: 'returned' })), true)
  assert.equal(isRemovedFromPreparation(savedRow('elective')), false)
  assert.equal(isRemovedFromPreparation(savedRow('elective', { is_selected: false, status: 'submitted' })), false)
  assert.equal(isRemovedFromPreparation(savedRow('elective', { is_selected: false }, { status: 'open' })), false)
  assert.equal(isRemovedFromPreparation({ program_course_id: 3, course_type: 'elective' }), false)
})
