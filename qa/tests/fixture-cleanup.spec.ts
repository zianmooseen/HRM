import { randomUUID } from 'node:crypto';
import { api, cleanupEmployees, expect, test } from '../support/fixtures.js';

test('HRM-029 guarded employee cleanup survives a rate-limited delete and an assertion failure', async ({ page, context }) => {
  const code = 'QA-CLEANUP-' + randomUUID().slice(0, 8);
  const created = await api(context, 'A.admin', '/employees', 'POST', {
    employee_code: code, first_name: 'Synthetic', last_name: 'Cleanup', status: 'draft',
  });
  expect(created.status()).toBe(201);
  const employee = (await created.json()).data.employee;
  const endpoint = `/api/employees/${employee.id}`;
  await page.goto('/employees');
  await page.route(`**${endpoint}`, async route => {
    if (route.request().method() === 'DELETE') {
      await route.fulfill({ status: 429, json: { success: false, message: 'Synthetic rate limit.' } });
    } else {
      await route.continue();
    }
  });

  await expect(async () => {
    try {
      const status = await page.evaluate(async path => (await fetch(path, { method: 'DELETE' })).status, endpoint);
      expect(status).toBe(429);
      throw new Error('Synthetic assertion failure');
    } finally {
      cleanupEmployees(context);
    }
  }).rejects.toThrow('Synthetic assertion failure');

  cleanupEmployees(context);
  expect((await api(context, 'A.admin', `/employees/${employee.id}`)).status()).toBe(404);
});
