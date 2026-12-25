import { test, expect, api, budget, note, trackEmployee } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';
import type { Locator, Page } from '@playwright/test';

async function ready(page: Page, url: string) {
  await page.goto(url, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => Boolean((document.querySelector('#__nuxt') as HTMLElement & { __vue_app__?: unknown })?.__vue_app__));
}

async function linkedErrors(page: Page, control: Locator, messages: string[]) {
  await expect(control).toHaveAttribute('aria-invalid', 'true');
  const ids = (await control.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
  expect(ids.length).toBeGreaterThan(0);
  const descriptions = await page.evaluate(refs => refs.map(id => document.getElementById(id)?.textContent || '').join('\n'), ids);
  for (const message of messages) expect(descriptions).toContain(message);
}

async function requiredFields(page: Page, code: string) {
  await page.getByTestId('employee-code').fill(code);
  await page.getByTestId('employee-first-name').fill('Validation');
  await page.getByTestId('employee-last-name').fill('Regression');
}

test('HRM-013 duplicate create code focuses its linked error and can be corrected without losing input', async ({ page, context }, info) => {
  await note(info, ['Submit a real duplicate employee code', 'Check server 422, field error association, focus and retained inputs', 'Correct the code and create exactly one employee']);
  await budget('A.admin', 12);
  const code = 'QA-VALID-' + randomUUID().slice(0, 8);
  let id: number | undefined;
  try {
    await ready(page, '/employees/create');
    await requiredFields(page, 'QA-A-AR');
    await page.getByLabel('Phone', { exact: true }).fill('0501234567');
    const response = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/employees');
    await page.getByTestId('employee-submit').click();
    const result = await response;
    expect(result.status()).toBe(422);
    const errors = (await result.json()).errors;
    const input = page.getByTestId('employee-code');
    await linkedErrors(page, input, errors.employee_code);
    await expect(input).toBeFocused();
    await expect(page.getByTestId('employee-first-name')).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.getByTestId('employee-first-name')).toHaveValue('Validation');
    await expect(page.getByLabel('Phone', { exact: true })).toHaveValue('0501234567');
    await expect(page.locator('form > [role="alert"]')).toBeVisible();
    await input.fill(code);
    await page.locator('#employee-date_of_birth').fill('2099-01-01');
    const secondResponse = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/employees');
    await page.getByTestId('employee-submit').click();
    const second = await secondResponse;
    expect(second.status()).toBe(422);
    await linkedErrors(page, page.locator('#employee-date_of_birth'), (await second.json()).errors.date_of_birth);
    await expect(input).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#employee-employee_code-error')).toHaveCount(0);
    await expect(page.locator('#employee-date_of_birth')).toBeFocused();
    await page.locator('#employee-date_of_birth').fill('1990-01-01');
    await page.getByTestId('employee-submit').click();
    await expect(page).toHaveURL(/\/employees\/\d+$/);
    id = Number(new URL(page.url()).pathname.split('/').pop());
    trackEmployee(context, 'A', id, code);
    const rows = (await (await api(context, 'A.admin', '/employees?search=' + code)).json()).data.employees;
    expect(rows).toHaveLength(1);
    expect(rows[0].phone).toBe('0501234567');
  } finally { if (id) trackEmployee(context, 'A', id, code); }
});

test('HRM-013 multiple server errors retain IBAN help, dates and valid zero compensation', async ({ page, context }, info) => {
  await note(info, ['Trigger real server boundary/date/IBAN validation on several fields', 'Require linked messages for every failed field and preserve the IBAN hint', 'Fix fields and confirm zero salary is still valid']);
  await budget('A.admin', 12);
  const code = 'QA-BOUND-' + randomUUID().slice(0, 8);
  let id: number | undefined;
  try {
    await ready(page, '/employees/create');
    await requiredFields(page, 'X'.repeat(51));
    await page.getByLabel('Phone', { exact: true }).fill('1'.repeat(51));
    await page.getByLabel('Date of birth', { exact: true }).fill('2099-01-01');
    await page.getByLabel('Contract start date', { exact: true }).fill('2026-11-10');
    await page.getByLabel('Contract end date', { exact: true }).fill('2026-11-09');
    await page.getByLabel('UAE IBAN', { exact: false }).fill('AE123');
    await page.getByLabel('Basic salary', { exact: true }).fill('0');
    const response = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/employees');
    await page.getByTestId('employee-submit').click();
    const result = await response;
    expect(result.status()).toBe(422);
    const errors = (await result.json()).errors;
    for (const field of ['employee_code', 'phone', 'date_of_birth', 'contract_end_date', 'bank_iban']) {
      await linkedErrors(page, page.locator('#employee-' + field), errors[field]);
    }
    const iban = page.locator('#employee-bank_iban');
    expect((await iban.getAttribute('aria-describedby'))?.split(/\s+/)).toContain('bank-iban-help');
    await expect(page.locator('#bank-iban-help')).toBeVisible();
    await expect(page.getByTestId('employee-code')).toBeFocused();
    await expect(page.locator('#employee-basic_salary')).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#employee-basic_salary')).toHaveValue('0');
    await expect(page.locator('#employee-contract_end_date')).toHaveValue('2026-11-09');
    await page.getByTestId('employee-code').fill(code);
    await page.locator('#employee-phone').fill('0501234567');
    await page.locator('#employee-date_of_birth').fill('1990-01-01');
    await page.locator('#employee-contract_end_date').fill('2026-11-10');
    await iban.fill('');
    await page.getByTestId('employee-submit').click();
    await expect(page).toHaveURL(/\/employees\/\d+$/);
    id = Number(new URL(page.url()).pathname.split('/').pop());
    trackEmployee(context, 'A', id, code);
    const employee = (await (await api(context, 'A.admin', '/employees/' + id)).json()).data.employee;
    expect(employee.basic_salary).toBe('0.00');
    expect(employee.contract_end_date).toBe('2026-11-10');
  } finally { if (id) trackEmployee(context, 'A', id, code); }
});

test('HRM-013 edit errors are linked and failed validation preserves the employee version', async ({ page, context }, info) => {
  await note(info, ['Create an isolated draft then edit it using an existing code', 'Check real 422 with focused field error and retained unsaved phone', 'Verify persisted data/version unchanged, correct the code and save once']);
  await budget('A.admin', 16);
  const code = 'QA-EDITERR-' + randomUUID().slice(0, 8);
  const created = await api(context, 'A.admin', '/employees', 'POST', { employee_code: code, first_name: 'Edit', last_name: 'Validation', status: 'draft' });
  expect(created.status()).toBe(201);
  const original = (await created.json()).data.employee;
  try {
    await ready(page, '/employees/' + original.id + '/edit');
    await page.getByRole('textbox', { name: 'Employee code', exact: true }).fill('QA-A-AR');
    await page.getByLabel('Phone', { exact: true }).fill('Unsaved phone');
    const response = page.waitForResponse(r => r.request().method() === 'PUT' && new URL(r.url()).pathname === '/api/employees/' + original.id);
    await page.getByRole('button', { name: 'Save employee', exact: true }).click();
    const result = await response;
    expect(result.status()).toBe(422);
    const input = page.locator('#employee-employee_code');
    await linkedErrors(page, input, (await result.json()).errors.employee_code);
    await expect(input).toBeFocused();
    await expect(page.getByLabel('Phone', { exact: true })).toHaveValue('Unsaved phone');
    const persisted = (await (await api(context, 'A.admin', '/employees/' + original.id)).json()).data.employee;
    expect(persisted.employee_code).toBe(code);
    expect(persisted.phone).toBe(original.phone);
    expect(persisted.version).toBe(original.version);
    await input.fill(code);
    await page.getByRole('button', { name: 'Save employee', exact: true }).click();
    await expect(page).toHaveURL(new RegExp('/employees/' + original.id + '$'));
    const updated = (await (await api(context, 'A.admin', '/employees/' + original.id)).json()).data.employee;
    expect(updated.phone).toBe('Unsaved phone');
    expect(updated.version).toBe(original.version + 1);
  } finally { trackEmployee(context, 'A', original.id, original.employee_code); }
});
