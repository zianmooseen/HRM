import { test, expect, api, note } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test('HRM-001 deletion error is visible and reassignment allows deletion', async ({ page, context }, info) => {
  await note(info, ['Create a branch and assigned employee', 'Delete through the branch screen; require visible conflict and preserved row', 'Clear the employee branch with its current version', 'Delete again and verify the branch disappears']);
  const code = 'REF-' + randomUUID().slice(0, 8);
  const branchResponse = await api(context, 'A.admin', '/branches', 'POST', { name: code, code, status: 'active' });
  expect(branchResponse.status()).toBe(201);
  const branch = (await branchResponse.json()).data.branch;
  const employeeResponse = await api(context, 'A.admin', '/employees', 'POST', {
    employee_code: code, first_name: 'Deletion', last_name: 'Fixture', status: 'draft', branch_id: branch.id,
  });
  expect(employeeResponse.status()).toBe(201);
  const employee = (await employeeResponse.json()).data.employee;
  await page.goto('/settings/branches');
  const row = page.getByRole('row').filter({ hasText: code });
  await expect(row).toBeVisible();
  await row.getByRole('button', { name: 'Delete', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('Reassign its dependencies');
  await expect(row).toBeVisible();
  const update = await api(context, 'A.admin', '/employees/' + employee.id, 'PUT', {
    employee_code: employee.employee_code, first_name: employee.first_name, last_name: employee.last_name,
    status: employee.status, version: employee.version, branch_id: null,
  });
  expect(update.status()).toBe(200);
  await row.getByRole('button', { name: 'Delete', exact: true }).click();
  await expect(row).toHaveCount(0);
  await expect(page.getByRole('alert')).toHaveCount(0);
  expect((await (await api(context, 'A.admin', '/employees/' + employee.id)).json()).data.employee.branch_id).toBeNull();
});
