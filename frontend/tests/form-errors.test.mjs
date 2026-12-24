import assert from 'node:assert/strict'
import test from 'node:test'
import { validationFieldErrors, formFieldAttributes, formFieldErrorId } from '../app/utils/form-errors.ts'

test('preserves multiple server messages on each field without changing the payload', () => {
  const cause = { errors: { employee_code: ['Already used.', 'Choose another code.'], bank_iban: ['Invalid IBAN.'] } }
  const actual = validationFieldErrors(cause)
  assert.deepEqual(actual, cause.errors)
  assert.notEqual(actual, cause.errors)
  assert.notEqual(actual.employee_code, cause.errors.employee_code)
})

test('non-validation errors do not mark arbitrary fields invalid', () => {
  for (const error of [null, undefined, '', new Error('Network failure'), { message: 'Not authorized.' },
    { code: 'employee_version_conflict', message: 'Reload employee.' }, { errors: null }, { errors: [] }, { errors: 'invalid' }]) {
    assert.deepEqual(validationFieldErrors(error), {})
  }
})

test('ignores empty or malformed field messages while retaining valid strings', () => {
  assert.deepEqual(validationFieldErrors({ errors: { empty: [], blank: [' ', ''], bad: 'Invalid',
    mixed: [null, 0, {}, 'Actual server error.'], nested: { field: ['No'] } } }), { mixed: ['Actual server error.'] })
})

test('does not mutate prototypes when handling server keys', () => {
  const errors = validationFieldErrors(JSON.parse('{"errors":{"__proto__":["Invalid"]}}'))
  assert.equal(Object.getPrototypeOf(errors), Object.prototype)
  assert.deepEqual(Object.getOwnPropertyDescriptor(errors, '__proto__').value, ['Invalid'])
  assert.equal({}.polluted, undefined)
})

test('invalid control references its field message and keeps existing hint IDs', () => {
  assert.deepEqual(formFieldAttributes('employee', 'bank_iban', ['Invalid'], 'bank-iban-help bank-iban-help'), {
    id: 'employee-bank_iban', 'aria-invalid': 'true', 'aria-describedby': 'bank-iban-help employee-bank_iban-error',
  })
  assert.equal(formFieldErrorId('employee', 'bank_iban'), 'employee-bank_iban-error')
})

test('clearing validation removes error associations and preserves only the hint', () => {
  assert.deepEqual(formFieldAttributes('employee', 'bank_iban', [], 'bank-iban-help'), {
    id: 'employee-bank_iban', 'aria-invalid': undefined, 'aria-describedby': 'bank-iban-help',
  })
  assert.deepEqual(formFieldAttributes('employee', 'employee_code'), {
    id: 'employee-employee_code', 'aria-invalid': undefined, 'aria-describedby': undefined,
  })
})
