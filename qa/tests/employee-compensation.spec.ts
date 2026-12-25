import { test, expect, api, cleanupEmployees, manifest, login, trackEmployee } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

const payload = (extra = {}) => ({ employee_code: 'HRM003-' + randomUUID().slice(0, 8), first_name: 'Salary', last_name: 'Regression', status: 'draft', ...extra });

test('HRM-031 employee salary inputs submit fractional amounts and preserve cents', async ({ page, context }) => {
  const data = payload();
  await page.goto('/employees/create');
  await page.waitForFunction(() => Boolean((document.querySelector('#__nuxt') as HTMLElement & { __vue_app__?: unknown })?.__vue_app__));
  await page.getByTestId('employee-code').fill(data.employee_code);
  await page.getByTestId('employee-first-name').fill(data.first_name);
  await page.getByTestId('employee-last-name').fill(data.last_name);
  await page.getByLabel('Basic salary', { exact: true }).fill('1000.50');
  await page.getByLabel('Monthly package estimate', { exact: true }).fill('9000.99');
  expect(await page.getByLabel('Basic salary', { exact: true }).evaluate((input: HTMLInputElement) => input.validity.valid)).toBe(true);
  const created = page.waitForResponse(response => new URL(response.url()).pathname === '/api/employees' && response.request().method() === 'POST');
  await page.getByTestId('employee-submit').click();
  const response = await created;
  expect(response.status()).toBe(201);
  const employee = (await response.json()).data.employee;
  const persisted = await api(context, 'A.admin', `/employees/${employee.id}`);
  expect(persisted.status()).toBe(200);
  expect((await persisted.json()).data.employee).toMatchObject({ basic_salary: '1000.50', monthly_salary: '9000.99' });
});

test('HRM-003 authorized salary creation UI and existing updates', async ({ page, context }) => {
  await page.goto('/employees/create');
  await expect(page.getByLabel('Basic salary', { exact: true })).toBeVisible();
  await expect(page.getByLabel('Monthly package estimate')).toBeVisible();
  const data = payload({ basic_salary: 0, monthly_salary: 12000 });
  const response = await api(context, 'A.admin', '/employees', 'POST', data);
  expect(response.status()).toBe(201);
  const employee = (await response.json()).data.employee;
  const url = '/employees/' + employee.id;
  try {
    expect(employee.basic_salary).toBe('0.00');
    expect(employee.monthly_salary).toBe('12000.00');
    const update = await api(context, 'A.admin', url, 'PUT', { ...data, version: employee.version, basic_salary: 9000 });
    expect(update.status()).toBe(200);
    expect((await update.json()).data.employee.basic_salary).toBe('9000.00');
  } finally {
    cleanupEmployees(context);
    expect((await api(context, 'A.admin', url)).status()).toBe(404);
  }
});

test.describe('HR salary restrictions', () => {
  test.use({ accountKey: 'A.hr_manager' });
  test('HRM-003 HR create form omits salary and creates an employee without it', async ({ page, browser, context }) => {
    const code = payload().employee_code;
    await page.goto('/employees/create');
    await expect(page.getByLabel('Basic salary', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Monthly package estimate')).toHaveCount(0);
    await page.getByTestId('employee-code').fill(code);
    await page.getByTestId('employee-first-name').fill('Salary');
    await page.getByTestId('employee-last-name').fill('Restricted');
    const request = page.waitForRequest(r => r.url().endsWith('/api/employees') && r.method() === 'POST');
    const response = page.waitForResponse(r => r.url().endsWith('/api/employees') && r.request().method() === 'POST');
    await page.getByTestId('employee-submit').click();
    const submitted = (await request).postDataJSON();
    const created = await response;
    expect(created.status()).toBe(201);
    const employee = (await created.json()).data.employee;
    trackEmployee(context, 'A', employee.id, code);
    try {
      expect(submitted).not.toHaveProperty('basic_salary');
      expect(submitted).not.toHaveProperty('monthly_salary');
      expect(employee).not.toHaveProperty('basic_salary');
      expect(employee).not.toHaveProperty('monthly_salary');
      await expect(page).toHaveURL(new RegExp('/employees/' + employee.id + '$'));
    } finally {
      const admin = await browser.newContext({ baseURL: process.env.QA_BASE_URL, storageState: { cookies: [], origins: [] } });
      try {
        await login(await admin.newPage(), 'A.admin');
        const url = '/employees/' + employee.id;
        cleanupEmployees(context);
        expect((await api(admin, 'A.admin', url)).status()).toBe(404);
      } finally {
        await admin.close();
      }
    }
  });

  test('HRM-003 direct salary payloads fail without creating records or affecting another tenant', async ({ context, browser }) => {
    const b = await browser.newContext({ baseURL: process.env.QA_BASE_URL, storageState: { cookies: [], origins: [] } });
    try {
      await login(await b.newPage(), 'B.admin');
      const before = (await (await api(b, 'B.admin', '/employees/7001')).json()).data.employee;
      for (const extra of [{ basic_salary: 9000 }, { monthly_salary: 12000 }, { basic_salary: null }, { basic_salary: 0 }, { basic_salary: { value: 9000 } }, { compensation: { basic_salary: 9000 } }, { salary_components: [{ amount: 9000 }] }]) {
        const data = payload(extra);
        const response = await api(context, 'A.hr_manager', '/employees', 'POST', data);
        expect(response.status()).toBe(403);
        expect(await response.json()).toEqual({ success: false, message: 'You are not authorized to perform this action.' });
        const rows = (await (await api(context, 'A.hr_manager', '/employees?search=' + data.employee_code)).json()).data.employees;
        expect(rows).toHaveLength(0);
      }
      const forged = await api(context, 'A.hr_manager', '/employees', 'POST', payload({ branch_id: manifest.companies.B.foreign_branch_id, basic_salary: 9000 }));
      expect([403, 422]).toContain(forged.status());
      const after = (await (await api(b, 'B.admin', '/employees/7001')).json()).data.employee;
      expect(after.basic_salary).toBe(before.basic_salary);
      expect(after.monthly_salary).toBe(before.monthly_salary);
    } finally { await b.close(); }
  });
});
