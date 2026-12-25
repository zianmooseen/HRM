import { readFile } from 'node:fs/promises';
import { api, expect, login, manifest, note, test } from '../support/fixtures.js';

test('SUB-017 @regression download respects tenant and reconciles invoice dates and amounts', async ({ browser, context, page }, info) => {
  await note(info, [
    'Open Company settings as tenant A and download its invoice.',
    'Verify the downloaded document contains the recorded company, period, currency and amounts.',
    'Sign in independently to tenant B and confirm that it cannot download tenant A’s invoice.',
  ]);
  const summary = await api(context, 'A.admin', '/billing/current');
  expect(summary.status()).toBe(200);
  const invoice = (await summary.json()).data.billing_invoices.find((row: { invoice_number: string }) => row.invoice_number === 'QA-A-001');
  expect(invoice).toBeDefined();

  await page.goto('/settings/company');
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    page.getByRole('link', { name: 'Download invoice QA-A-001', exact: true }).click(),
  ]);
  expect(download.suggestedFilename()).toBe(`invoice-${invoice.id}.html`);
  const document = await readFile(await download.path(), 'utf8');
  expect(document).toContain(manifest.companies.A.company);
  expect(document).toContain('QA-A-001');
  expect(document).toContain('2026-12-01 to 2026-12-31');
  expect(document).toContain('AED 799.00');
  expect(document).toContain('AED 39.95');
  expect(document).toContain('AED 838.95');
  expect(document).not.toContain('QA-B-001');

  const tenantB = await browser.newContext({ baseURL: process.env.QA_BASE_URL, storageState: { cookies: [], origins: [] } });
  try {
    await login(await tenantB.newPage(), 'B.admin');
    const foreign = await api(tenantB, 'B.admin', `/billing/invoices/${invoice.id}/download`);
    expect(foreign.status()).toBe(404);
    expect(await foreign.text()).not.toContain('QA-A-001');
  } finally {
    await tenantB.close();
  }
});
