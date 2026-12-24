import { test, expect, api, note } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test.describe('HRM-004 HR attendance dates', () => {
  test.use({ accountKey: 'A.hr_manager', timezoneId: 'America/New_York' });
  test('HRM-004 HR defaults use Dubai time, preserve drafts and edit dates, and save the exact date', async ({ page, context }, info) => {
    await note(info, ['Use a New York browser and Dubai company at UAE year-end midnight', 'Check attendance and correction defaults', 'Preserve a manual date until cancellation', 'Reopen after midnight and save; require exact API date', 'Edit the record on another day without shifting its saved date']);
    await page.clock.setFixedTime(new Date('2026-12-31T20:00:00Z'));
    const code = 'DATE-' + randomUUID().slice(0, 8);
    const response = await api(context, 'A.hr_manager', '/employees', 'POST', { employee_code: code, first_name: code, last_name: 'Date', status: 'active' });
    expect(response.status()).toBe(201);
    const employee = (await response.json()).data.employee;
    await page.goto('/attendance');
    const attendance = page.locator('.action-form-panel').first();
    const correction = page.locator('.action-form-panel').nth(1);
    await attendance.getByRole('button', { name: 'New attendance record', exact: true }).click();
    await expect(attendance.getByLabel('Date', { exact: true })).toHaveValue('2027-01-01');
    await page.getByRole('button', { name: 'Request attendance correction', exact: true }).click();
    await expect(correction.getByLabel('Date', { exact: true })).toHaveValue('2027-01-01');
    await attendance.getByLabel('Date', { exact: true }).fill('2026-12-29');
    await page.clock.setFixedTime(new Date('2027-01-01T20:00:00Z'));
    await expect(attendance.getByLabel('Date', { exact: true })).toHaveValue('2026-12-29');
    await attendance.getByRole('button', { name: 'Cancel', exact: true }).first().click();
    await attendance.getByRole('button', { name: 'New attendance record', exact: true }).click();
    await expect(attendance.getByLabel('Date', { exact: true })).toHaveValue('2027-01-02');
    await correction.getByRole('button', { name: 'Cancel', exact: true }).first().click();
    await page.getByRole('button', { name: 'Request attendance correction', exact: true }).click();
    await expect(correction.getByLabel('Date', { exact: true })).toHaveValue('2027-01-02');
    await attendance.getByRole('combobox', { name: /^Employee/ }).selectOption(String(employee.id));
    await attendance.getByLabel('Check in', { exact: true }).fill('09:00');
    await attendance.getByLabel('Check out', { exact: true }).fill('18:00');
    const savedResponse = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/attendance-records');
    await attendance.getByRole('button', { name: 'Create attendance', exact: true }).click();
    expect((await savedResponse).status()).toBe(201);
    const rows = (await (await api(context, 'A.hr_manager', '/attendance-records?employee_id=' + employee.id)).json()).data.attendance_records;
    expect(rows).toHaveLength(1); expect(rows[0].date).toBe('2027-01-02');
    await page.clock.setFixedTime(new Date('2027-01-02T20:00:00Z'));
    await page.getByRole('row').filter({ hasText: code }).getByRole('button', { name: 'Edit', exact: true }).click();
    await expect(attendance.getByLabel('Date', { exact: true })).toHaveValue('2027-01-02');
  });
});

test.describe('HRM-004 employee corrections', () => {
  test.use({ accountKey: 'A.employee', timezoneId: 'America/New_York' });
  test('HRM-004 self-service correction resets to current company date after midnight and persists it', async ({ page, context }) => {
    await page.clock.setFixedTime(new Date('2026-12-31T20:30:00Z'));
    await page.goto('/my/attendance');
    const panel = page.locator('.action-form-panel');
    await page.getByRole('button', { name: 'Request attendance correction', exact: true }).click();
    await expect(panel.getByLabel('Date', { exact: true })).toHaveValue('2027-01-01');
    await panel.getByLabel('Date', { exact: true }).fill('2026-12-29');
    await page.clock.setFixedTime(new Date('2027-01-01T20:00:00Z'));
    await panel.getByRole('button', { name: 'Cancel', exact: true }).first().click();
    await page.getByRole('button', { name: 'Request attendance correction', exact: true }).click();
    await expect(panel.getByLabel('Date', { exact: true })).toHaveValue('2027-01-02');
    await panel.getByLabel('Check in', { exact: true }).fill('09:00');
    await panel.getByLabel('Check out', { exact: true }).fill('18:00');
    await panel.getByLabel('Reason', { exact: true }).fill('Synthetic business date regression');
    const savedResponse = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/attendance-correction-requests');
    await panel.getByRole('button', { name: 'Submit correction', exact: true }).click();
    expect((await savedResponse).status()).toBe(201);
    const rows = (await (await api(context, 'A.employee', '/attendance-correction-requests')).json()).data.attendance_correction_requests;
    expect(rows.some((row: { date: string, reason: string }) => row.date === '2027-01-02' && row.reason === 'Synthetic business date regression')).toBe(true);
  });
});

test('HRM-004 configured company timezone wins over the Dubai browser timezone', async ({ page, context }) => {
  const response = await api(context, 'A.admin', '/company'); expect(response.status()).toBe(200);
  const original = (await response.json()).data.company;
  try {
    await page.clock.setFixedTime(new Date('2027-01-01T02:00:00Z'));
    await page.goto('/settings/company');
    await page.getByRole('button', { name: 'Edit company', exact: true }).click();
    await page.getByLabel('Timezone', { exact: true }).fill('America/New_York');
    await page.getByRole('button', { name: 'Save company', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Company saved.');
    await page.getByLabel('Search navigation', { exact: true }).fill('Attendance');
    await page.getByRole('link', { name: 'Attendance', exact: true }).click();
    await page.getByRole('button', { name: 'New attendance record', exact: true }).click();
    await expect(page.locator('.action-form-panel').first().getByLabel('Date', { exact: true })).toHaveValue('2026-12-31');
  } finally {
    expect((await api(context, 'A.admin', '/company', 'PUT', original)).status()).toBe(200);
  }
});
