import { test, expect, api, note } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test.describe('HRM-011 platform history', () => {
  test.use({ accountKey: 'platform' });
  test('HRM-011 platform administrator can filter and open a global plan audit without company selection', async ({ page, context }, info) => {
    await note(info, ['Create an audited plan using the existing platform endpoint', 'Load global history without company/branch selection', 'Filter by module, action, actor and date', 'Open the exact event and its raw snapshot']);
    const actor = (await (await api(context, 'platform', '/me')).json()).data.user;
    const code = 'AUD-' + randomUUID().slice(0, 8);
    const response = await api(context, 'platform', '/platform/billing/plans', 'POST', { name: code, code, billing_cycle: 'monthly', price: '10.00', currency: 'AED', status: 'active' });
    expect(response.status()).toBe(201);
    const plan = (await response.json()).data.subscription_plan;
    const history = await api(context, 'platform', '/platform/audit-logs?module=subscription_plan');
    expect(history.status()).toBe(200);
    const log = (await history.json()).data.audit_logs.find((row: { auditable_id: number }) => row.auditable_id === plan.id);
    expect(log).toBeTruthy(); expect(log.actor_user_id).toBe(actor.id); expect(log.created_at).toBeTruthy(); expect(log.company_id).toBeNull();
    await page.goto('/platform/audit-logs');
    await expect(page.getByRole('heading', { name: 'Audit Logs', exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Company and branch filters', exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Employee ID', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Company ID', { exact: true })).toBeVisible();
    await page.getByRole('combobox', { name: /^Module/ }).selectOption('subscription_plan');
    await page.getByLabel('Action contains', { exact: true }).fill('subscription_plan.created');
    await page.getByLabel('Actor user ID', { exact: true }).fill(String(actor.id));
    await page.getByLabel('From', { exact: true }).fill(log.created_at.slice(0, 10));
    await page.getByLabel('To', { exact: true }).fill(log.created_at.slice(0, 10));
    await page.getByRole('button', { name: 'Search', exact: true }).click();
    const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: 'SubscriptionPlan #' + plan.id, exact: true }) });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Details for event ' + log.id, exact: true }).click();
    await page.getByRole('button', { name: 'Raw', exact: true }).click();
    await expect(page.locator('#raw-audit-snapshots')).toContainText(code);
  });
});

test('HRM-011 client audit screen retains tenant history and cannot read platform events', async ({ page, context }) => {
  const code = 'AUD-CLIENT-' + randomUUID().slice(0, 8);
  const response = await api(context, 'A.admin', '/employees', 'POST', { employee_code: code, first_name: code, last_name: 'Audit', status: 'draft' });
  expect(response.status()).toBe(201);
  const employee = (await response.json()).data.employee;
  expect((await api(context, 'A.admin', '/platform/audit-logs')).status()).toBe(403);
  const paths: string[] = [];
  page.on('response', r => { const path = new URL(r.url()).pathname; if (path.endsWith('/audit-logs')) paths.push(path); });
  await page.goto('/platform/audit-logs');
  await expect(page.getByLabel('Company ID', { exact: true })).toHaveCount(0);
  await page.getByLabel('Employee ID', { exact: true }).fill(String(employee.id));
  await page.getByRole('button', { name: 'Search', exact: true }).click();
  await expect(page.getByRole('row').filter({ has: page.getByRole('cell', { name: 'Employee #' + employee.id, exact: true }) })).toBeVisible();
  expect(paths).toContain('/api/audit-logs'); expect(paths).not.toContain('/api/platform/audit-logs');
});
