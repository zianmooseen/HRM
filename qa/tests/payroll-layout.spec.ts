import { test, expect, note, api, budget } from '../support/fixtures.js';
import type { Page } from '@playwright/test';

async function layout(page: Page) {
  return page.evaluate(() => ({
    viewport: window.innerWidth,
    document: document.documentElement.scrollWidth,
    offenders: [...document.querySelectorAll<HTMLElement>('#main-content *')]
      .filter(element => { const bounds = element.getBoundingClientRect(); return bounds.width > 0 && bounds.right > innerWidth + 1; })
      .slice(0, 24).map(element => ({ tag: element.tagName, class: element.className, width: element.getBoundingClientRect().width,
        right: element.getBoundingClientRect().right, client: element.clientWidth, scroll: element.scrollWidth,
        minWidth: getComputedStyle(element).minWidth, columns: getComputedStyle(element).gridTemplateColumns,
      })),
  }));
}

for (const width of [320, 390, 768, 981, 1440]) {
  test(`HRM-012 payroll stays inside ${width}px while loading and after real data arrives`, async ({ page }, info) => {
    await note(info, ['Hold only the payroll-period GET request; preserve its real backend response', 'Measure document and overflowing element bounds while Loading payroll is visible', 'Release the request and measure the loaded screen', 'Keep table data accessible through local scrolling']);
    await page.setViewportSize({ width, height: 900 });
    let release!: () => void;
    let arrived!: () => void;
    const held = new Promise<void>(resolve => { release = resolve; });
    const requested = new Promise<void>(resolve => { arrived = resolve; });
    await page.route(/\/api\/payroll-periods(?:\?|$)/, async route => {
      arrived(); await held; await route.continue();
    });
    let pending: Awaited<ReturnType<typeof layout>>;
    try {
      await page.goto('/payroll', { waitUntil: 'domcontentloaded' });
      await requested;
      await expect(page.getByText('Loading payroll...', { exact: true })).toBeVisible();
      pending = await layout(page);
      await info.attach('loading-layout', { body: JSON.stringify(pending, null, 2), contentType: 'application/json' });
      await info.attach('loading-screen', { body: await page.screenshot(), contentType: 'image/png' });
    } finally {
      release();
    }
    await expect(page.getByText('Loading payroll...', { exact: true })).toHaveCount(0);
    await expect(page.locator('main p.error:visible')).toHaveCount(0);
    const loaded = await layout(page);
    await info.attach('loaded-layout', { body: JSON.stringify(loaded, null, 2), contentType: 'application/json' });
    expect.soft(pending.document, 'Loading state must fit the viewport').toBeLessThanOrEqual(pending.viewport + 1);
    expect(loaded.document, 'Loaded state must fit the viewport').toBeLessThanOrEqual(loaded.viewport + 1);
  });
}

test('HRM-012 long employee names, payslips, empty filters and open forms remain accessible', async ({ page, context }, info) => {
  await budget('A.admin', 12);
  const periods = (await (await api(context, 'A.admin', '/payroll-periods')).json()).data.payroll_periods;
  const period = periods.find((row: { payslips_count: number }) => row.payslips_count > 0);
  expect(period, 'The real fixture must include generated payslips').toBeTruthy();
  const detail = (await (await api(context, 'A.admin', '/payroll-periods/' + period.id)).json()).data;
  const employeeId = detail.payslips[0].employee.id;
  const original = (await (await api(context, 'A.admin', '/employees/' + employeeId)).json()).data.employee;
  const longName = 'PayrollEmployee'.repeat(15);
  const payload = (employee: typeof original, display_name: string) => ({
    employee_code: employee.employee_code, first_name: employee.first_name, last_name: employee.last_name,
    status: employee.status, version: employee.version, display_name,
  });
  const financialWrites: string[] = [];
  page.on('request', request => {
    const path = new URL(request.url()).pathname;
    if (request.method() !== 'GET' && /^\/api\/(payroll-periods|salary-components|employee-salary-components)(\/|$)/.test(path)) financialWrites.push(path);
  });
  try {
    expect((await api(context, 'A.admin', '/employees/' + employeeId, 'PUT', payload(original, longName))).status()).toBe(200);
    await page.setViewportSize({ width: 320, height: 900 });
    await page.goto('/payroll');
    const periodRegion = page.getByRole('region', { name: 'Payroll periods', exact: true });
    await expect(periodRegion).toBeVisible();
    await page.getByLabel('Filter payroll status', { exact: true }).fill('no_matching_status');
    await expect(periodRegion.getByText('No payroll periods found.', { exact: true })).toBeVisible();
    expect((await layout(page)).document).toBeLessThanOrEqual(321);
    await page.getByLabel('Filter payroll status', { exact: true }).fill('');
    const row = periodRegion.getByRole('row').filter({ has: page.getByRole('cell', { name: period.period_start + ' to ' + period.period_end, exact: true }) });
    await row.getByRole('button', { name: 'Open', exact: true }).click();
    const payslipRegion = page.getByRole('region', { name: 'Payslips', exact: true });
    await expect(payslipRegion.getByText(longName, { exact: true })).toBeVisible();
    for (const region of [periodRegion, payslipRegion, page.getByRole('region', { name: 'WPS exports', exact: true })]) {
      await expect(region).toHaveAttribute('tabindex', '0');
    }
    expect((await layout(page)).document).toBeLessThanOrEqual(321);
    await periodRegion.evaluate(element => { element.scrollLeft = 0; });
    await periodRegion.focus();
    await periodRegion.press('ArrowRight');
    await expect.poll(() => periodRegion.evaluate(element => element.scrollLeft)).toBeGreaterThan(0);
    for (const title of ['Add allowance or deduction', 'Assign pay item', 'Create payroll period']) {
      const trigger = page.getByRole('button', { name: title, exact: true }).first();
      await trigger.click();
      const panel = page.locator('.action-form-panel').filter({ has: page.getByRole('heading', { name: title, exact: true }) });
      for (const input of await panel.locator('input, select').all()) {
        const bounds = await input.boundingBox();
        expect(bounds).not.toBeNull();
        expect(bounds!.x).toBeGreaterThanOrEqual(0); expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(321);
      }
      expect((await layout(page)).document).toBeLessThanOrEqual(321);
      const cancel = panel.getByRole('button', { name: 'Cancel', exact: true });
      await expect(cancel).toHaveCount(1);
      const submit = panel.locator('button[type="submit"]');
      const [cancelBounds, submitBounds] = await Promise.all([cancel.boundingBox(), submit.boundingBox()]);
      expect(cancelBounds?.width).toBe(submitBounds?.width);
      expect(cancelBounds!.y).toBeGreaterThan(submitBounds!.y);
      await cancel.click();
      await expect(trigger).toBeVisible();
    }
    await payslipRegion.getByRole('link', { name: longName, exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`/employees/${employeeId}\\?payrollPeriod=${period.id}`));
    await page.getByRole('link', { name: 'Back to payroll period' }).click();
    await expect(page.getByRole('region', { name: 'Payslips', exact: true }).getByRole('link', { name: longName, exact: true })).toBeVisible();
    await page.goto('/payroll/wps');
    const batchTable = page.getByRole('region', { name: 'WPS salary transfer batches' });
    const firstBatch = batchTable.locator('tbody tr').first();
    await expect(firstBatch.getByRole('button', { name: 'Manage' })).toBeVisible();
    const batchNumber = (await firstBatch.locator('td').first().textContent())?.trim();
    await firstBatch.getByRole('button', { name: 'Manage' }).click();
    await expect(page.getByRole('heading', { name: `Manage ${batchNumber}` })).toBeFocused();
    await expect(page.getByRole('heading', { name: 'Transfer proof' })).toBeVisible();

    await page.goto('/employees');
    const employeeTable = page.getByRole('region', { name: 'Employees', exact: true });
    const employeeRows = employeeTable.locator('tbody tr');
    await expect(employeeRows).toHaveCount(20);
    await expect(employeeTable.locator('thead')).toHaveCSS('position', 'sticky');
    const firstCode = await employeeRows.first().locator('td').first().textContent();
    await page.getByRole('navigation', { name: 'Employees pagination' }).getByRole('button', { name: 'Next' }).click();
    await expect(employeeRows).toHaveCount(20);
    await expect(employeeRows.first().locator('td').first()).not.toHaveText(firstCode || '');
    await info.attach('expanded-mobile-layout', { body: JSON.stringify(await layout(page), null, 2), contentType: 'application/json' });
    expect(financialWrites, 'Opening and cancelling layout-check forms must not change payroll').toEqual([]);
  } finally {
    const current = (await (await api(context, 'A.admin', '/employees/' + employeeId)).json()).data.employee;
    expect((await api(context, 'A.admin', '/employees/' + employeeId, 'PUT', payload(current, original.display_name))).status()).toBe(200);
  }
});
