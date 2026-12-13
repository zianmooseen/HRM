import { test, expect, api } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test('HRM-021 stale employee form retains draft and reloads latest revision', async ({ page, context }) => {
  const data = { employee_code: 'VERSION-' + randomUUID().slice(0, 8), first_name: 'Version', last_name: 'Fixture', status: 'draft' };
  const created = await api(context, 'A.admin', '/employees', 'POST', data); expect(created.status()).toBe(201);
  const employee = (await created.json()).data.employee;
  await page.goto('/employees/' + employee.id + '/edit');
  await expect(page.getByLabel('Phone', { exact: true })).toBeVisible();
  await page.getByLabel('Phone', { exact: true }).fill('Unsaved B');
  const saved = await api(context, 'A.admin', '/employees/' + employee.id, 'PUT', { ...data, version: employee.version, phone: 'Saved A' });
  expect(saved.status()).toBe(200);
  await page.getByRole('button', { name: 'Save employee', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('employee record has changed');
  await expect(page.getByLabel('Phone', { exact: true })).toHaveValue('Unsaved B');
  await page.getByRole('button', { name: 'Reload latest information' }).click();
  await expect(page.getByLabel('Phone', { exact: true })).toHaveValue('Saved A');
  await page.getByText('Your unsaved draft', { exact: true }).click();
  await expect(page.getByLabel('Your unsaved draft', { exact: true })).toHaveValue(/Unsaved B/);
  await page.getByLabel('Phone', { exact: true }).fill('Reloaded C');
  await page.getByRole('button', { name: 'Save employee', exact: true }).click();
  await expect(page).toHaveURL(new RegExp('/employees/' + employee.id + '$'));
  const final = (await (await api(context, 'A.admin', '/employees/' + employee.id)).json()).data.employee;
  expect(final.phone).toBe('Reloaded C'); expect(final.version).toBe(employee.version + 2);
});
