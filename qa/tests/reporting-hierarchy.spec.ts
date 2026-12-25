import { test, expect, api } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test('HRM-002 descendants are excluded and direct cyclic assignments are rejected', async ({ page, context }) => {
  const create = async (name: string) => {
    const response = await api(context, 'A.admin', '/employees', 'POST', { employee_code: 'GRAPH-' + randomUUID().slice(0, 8), first_name: name, last_name: 'Hierarchy', status: 'active' });
    expect(response.status()).toBe(201); return (await response.json()).data.employee;
  };
  const a = await create('Manager A'); const b = await create('Report B'); const c = await create('Report C'); const d = await create('Available manager');
  const assign = async (employee: any, manager: number) => api(context, 'A.admin', '/employees/' + employee.id, 'PUT', {
    employee_code: employee.employee_code, first_name: employee.first_name, last_name: employee.last_name, status: employee.status, version: employee.version, manager_employee_id: manager,
  });
  expect((await assign(b, a.id)).status()).toBe(200); expect((await assign(c, b.id)).status()).toBe(200);
  await page.goto('/employees/' + a.id + '/edit');
  const manager = page.getByRole('combobox', { name: 'Manager', exact: true }); await expect(manager).toBeVisible();
  await page.getByRole('searchbox', { name: 'Search managers' }).fill('Hierarchy');
  await expect(manager.locator('option[value="' + d.id + '"]')).toHaveCount(1);
  await expect(manager.locator('option[value="' + b.id + '"]')).toHaveCount(0);
  await expect(manager.locator('option[value="' + c.id + '"]')).toHaveCount(0);
  await expect(manager.locator('option[value="' + a.id + '"]')).toHaveCount(0);
  const response = await assign(a, c.id); expect(response.status()).toBe(422);
  expect((await response.json()).errors.manager_employee_id).toBeTruthy();
  const persisted = (await (await api(context, 'A.admin', '/employees/' + a.id)).json()).data.employee;
  expect(persisted.manager_employee_id).toBeNull(); expect(persisted.version).toBe(a.version);
});
