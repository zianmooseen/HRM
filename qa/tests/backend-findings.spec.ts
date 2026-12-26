import { randomUUID } from 'node:crypto';
import { existsSync, readdirSync } from 'node:fs';
import path from 'node:path';
import type { APIResponse, BrowserContext } from '@playwright/test';
import { api, budget, expect, login, manifest, state, test } from '../support/fixtures.js';

const admin = 'A.admin';
const company = manifest.companies.A;

async function data(response: APIResponse, status: number) {
  expect(response.status(), `${response.url()} returned ${response.status()}`).toBe(status);
  return (await response.json()).data;
}

async function employee(context: BrowserContext, extra = {}) {
  const result = await api(context, admin, '/employees', 'POST', {
    employee_code: 'HRM-QA-' + randomUUID().slice(0, 12), first_name: 'Release', last_name: 'Fixture',
    status: 'active', hire_date: '2025-01-01', basic_salary: 9000, ...extra,
  });
  return (await data(result, 201)).employee;
}

function leave(employeeId: number, code: string, start: string, end = start) {
  return { employee_id: employeeId, leave_type_id: company.leave_types[code], start_date: start, end_date: end, reason: 'Synthetic QA release check' };
}

async function upload(context: BrowserContext, employeeId: number, name: string) {
  await budget(admin);
  const cookie = (await context.cookies()).find(c => c.name === 'XSRF-TOKEN');
  expect(cookie).toBeDefined();
  return context.request.post('/api/documents', {
    headers: { Accept: 'application/json', Origin: process.env.QA_BASE_URL!, 'X-XSRF-TOKEN': decodeURIComponent(cookie!.value) },
    multipart: { employee_id: String(employeeId), document_type: 'medical_certificate',
      file: { name, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% Synthetic QA\n%%EOF\n') } },
  });
}

async function payslip(context: BrowserContext, employeeId: number, start: string, end: string) {
  const period = (await data(await api(context, admin, '/payroll-periods', 'POST', {
    period_start: start, period_end: end,
  }), 201)).payroll_period;
  await data(await api(context, admin, `/payroll-periods/${period.id}/run`, 'POST'), 200);
  const detail = await data(await api(context, admin, `/payroll-periods/${period.id}`), 200);
  const slips = detail.payslips.filter((row: { employee_id: number }) => row.employee_id === employeeId);
  expect(slips).toHaveLength(1);
  return slips[0];
}

test('HRM-005 PAY-003 browser payroll prorates an employee hired halfway through a month', async ({ context }) => {
  const hire = await employee(context, { hire_date: '2027-04-16' });
  const slip = await payslip(context, hire.id, '2027-04-01', '2027-04-30');
  expect(slip.gross_pay).toBe('4500.00');
  expect(slip.net_pay).toBe('4500.00');
});

test('HRM-006 EMI-013 QA-CALC-003 browser compliance uses cumulative target and contribution rule', async ({ context }) => {
  const result = await data(await api(context, admin, '/compliance/emiratisation'), 200);
  const snapshot = result.snapshot;
  expect(snapshot.total_active_workers).toBeGreaterThanOrEqual(50);
  expect(snapshot.total_skilled_workers).toBeGreaterThan(0);
  expect(Number(snapshot.rule_snapshot_json.cumulative_target_percent)).toBe(10);
  expect(Number(snapshot.rule_snapshot_json.contribution_amount_per_missing_citizen)).toBe(120000);
  const required = Math.ceil(snapshot.total_skilled_workers / 10);
  expect(snapshot.required_uae_citizens).toBe(required);
  expect(snapshot.missing_uae_citizens).toBe(Math.max(0, required - snapshot.total_skilled_uae_citizens));
  expect(snapshot.estimated_contribution_amount).toBe(snapshot.missing_uae_citizens * 120000);
});

test('HRM-007 LEV-006 browser rejects overlap and retains one reservation', async ({ context }) => {
  const person = await employee(context);
  const request = leave(person.id, 'annual_leave', '2027-02-01', '2027-02-02');
  await data(await api(context, admin, '/leave-requests', 'POST', request), 201);
  const url = `/leave-balances?employee_id=${person.id}&leave_year=2027`;
  const balances = (await data(await api(context, admin, url), 200)).leave_balances;
  expect(Number(balances.find((row: { leave_type_id: number }) => row.leave_type_id === request.leave_type_id)?.pending_days)).toBe(2);
  const overlap = await api(context, admin, '/leave-requests', 'POST', { ...request, start_date: '2027-02-02', end_date: '2027-02-03' });
  expect(overlap.status()).toBe(422);
  expect((await overlap.json()).errors.start_date).toBeDefined();
  expect((await data(await api(context, admin, url), 200)).leave_balances).toEqual(balances);
  expect((await data(await api(context, admin, `/leave-requests?employee_id=${person.id}`), 200)).leave_requests).toHaveLength(1);
});

test('HRM-008 POL-012 E2E-004 sick pay reconciles from leave approval through the payslip', async ({ context }) => {
  const person = await employee(context, { monthly_salary: 12000 });
  const component = (await data(await api(context, admin, '/salary-components', 'POST', {
    code: 'QA-' + randomUUID().slice(0, 8), name: 'QA guaranteed allowance', type: 'earning', is_recurring: true, status: 'active',
  }), 201)).salary_component;
  await data(await api(context, admin, '/employee-salary-components', 'POST', {
    employee_id: person.id, salary_component_id: component.id, amount: 3000, effective_from: '2026-06-01', status: 'active',
  }), 201);
  const document = (await data(await upload(context, person.id, 'qa-medical.pdf'), 201)).document;
  const submit = (start: string, end: string) => api(context, admin, '/leave-requests', 'POST', {
    ...leave(person.id, 'sick_leave', start, end), medical_certificate_document_id: document.id,
  });
  const prior = (await data(await submit('2026-06-01', '2026-06-19'), 201)).leave_request;
  expect(Number(prior.working_days)).toBe(15);
  await data(await api(context, admin, `/leave-requests/${prior.id}/approve`, 'POST'), 200);
  const pending = (await data(await submit('2026-07-01', '2026-07-01'), 201)).leave_request;
  const calculation = (await data(await api(context, admin, `/leave-requests/${pending.id}/sick-pay`), 200)).calculation;
  expect(calculation.items.map((row: { pay_tier: string }) => row.pay_tier)).toEqual(['half_pay']);
  expect(Number(calculation.items[0].deduction_amount)).toBe(200);

  const approved = (await data(await api(context, admin, `/leave-requests/${pending.id}/approve`, 'POST'), 200)).leave_request;
  expect(approved.status).toBe('approved');
  expect(approved.pay_calculation_items).toHaveLength(1);
  const tier = approved.pay_calculation_items[0];
  expect(tier.pay_tier).toBe('half_pay');
  expect(tier.deduction_amount).toBe('200.00');
  const balances = (await data(await api(context, admin, `/leave-balances?employee_id=${person.id}&leave_year=2026`), 200)).leave_balances;
  const balance = balances.find((row: { leave_type_id: number }) => row.leave_type_id === approved.leave_type_id);
  expect(Number(balance?.pending_days)).toBe(0);
  expect(Number(balance?.used_days)).toBe(16);

  const slip = await payslip(context, person.id, '2026-07-01', '2026-07-31');
  expect(slip.gross_pay).toBe('12000.00');
  expect(slip.total_deductions).toBe('200.00');
  expect(slip.net_pay).toBe('11800.00');
  const deductions = slip.items.filter((item: { type: string }) => item.type === 'deduction');
  expect(deductions).toHaveLength(1);
  expect(deductions[0]).toMatchObject({
    amount: '200.00', metadata: { leave_pay_calculation_item_id: tier.id },
  });
});

test('HRM-009 RBAC-008 browser department manager cannot list or approve outside leave', async ({ context, browser }) => {
  const person = await employee(context, { department_id: null });
  const pending = (await data(await api(context, admin, '/leave-requests', 'POST', leave(person.id, 'annual_leave', '2027-02-04')), 201)).leave_request;
  const manager = await browser.newContext({ baseURL: process.env.QA_BASE_URL, storageState: { cookies: [], origins: [] } });
  const account = 'A.department_manager';
  try {
    await login(await manager.newPage(), account);
    const list = await data(await api(manager, account, `/leave-requests?employee_id=${person.id}`), 200);
    expect(list.leave_requests).toEqual([]);
    expect([403, 404]).toContain((await api(manager, account, `/leave-requests/${pending.id}/approve`, 'POST')).status());
    const persisted = (await data(await api(context, admin, `/leave-requests/${pending.id}`), 200)).leave_request;
    expect(persisted.status).toBe('pending');
  } finally {
    await manager.close();
  }
});

for (const mismatch of [false, true]) {
  test(mismatch ? 'HRM-015 COR-006 browser rejects a correction for a different record date' : 'HRM-014 COR-005 browser rejects duplicate pending corrections', async ({ context }) => {
    const person = await employee(context);
    const record = (await data(await api(context, admin, '/attendance-records', 'POST', {
      employee_id: person.id, date: '2026-11-09', check_in: '09:00', check_out: '18:00', status: 'present', source: 'manual',
    }), 201)).attendance_record;
    const request = { employee_id: person.id, attendance_record_id: record.id, date: mismatch ? '2026-11-10' : '2026-11-09',
      correction_type: 'wrong_time', requested_check_in: '08:00', requested_check_out: '18:00', requested_status: 'present', reason: 'Synthetic correction' };
    if (!mismatch) await data(await api(context, admin, '/attendance-correction-requests', 'POST', request), 201);
    expect((await api(context, admin, '/attendance-correction-requests', 'POST', request)).status()).toBe(422);
    const result = await data(await api(context, admin, '/attendance-correction-requests'), 200);
    expect(result.attendance_correction_requests.filter((row: { employee_id: number }) => row.employee_id === person.id)).toHaveLength(mismatch ? 0 : 1);
  });
}

test('HRM-016 DOC-012 browser failed document metadata write leaves no private blob', async ({ context }) => {
  const person = await employee(context);
  const files = path.join(state, 'storage', 'app', 'employee-documents', String(company.company_id), String(person.id));
  expect(existsSync(files)).toBe(false);
  expect((await upload(context, person.id, 'qa-hrm016-reject-metadata.pdf')).status()).toBe(500);
  const result = await data(await api(context, admin, `/documents?employee_id=${person.id}`), 200);
  expect(result.documents).toHaveLength(0);
  expect(existsSync(files) ? readdirSync(files) : []).toEqual([]);
});

test('HRM-017 POL-020 browser payroll deducts an approved unpaid day', async ({ context }) => {
  const person = await employee(context);
  const pending = (await data(await api(context, admin, '/leave-requests', 'POST', leave(person.id, 'unpaid_leave', '2027-05-03')), 201)).leave_request;
  await data(await api(context, admin, `/leave-requests/${pending.id}/approve`, 'POST'), 200);
  const slip = await payslip(context, person.id, '2027-05-01', '2027-05-31');
  expect(slip.gross_pay).toBe('9000.00');
  expect(slip.total_deductions).toBe('300.00');
  expect(slip.net_pay).toBe('8700.00');
});

test('HRM-018 PAY-013 browser payroll includes one-off earnings only in their period', async ({ context }) => {
  const person = await employee(context);
  const component = (await data(await api(context, admin, '/salary-components', 'POST', {
    code: 'QA-' + randomUUID().slice(0, 8), name: 'QA one-off earning', type: 'earning', is_recurring: false, status: 'active',
  }), 201)).salary_component;
  await data(await api(context, admin, '/employee-salary-components', 'POST', {
    employee_id: person.id, salary_component_id: component.id, amount: 500, effective_from: '2027-06-01', status: 'active',
  }), 201);
  expect((await payslip(context, person.id, '2027-06-01', '2027-06-30')).net_pay).toBe('9500.00');
  expect((await payslip(context, person.id, '2027-07-01', '2027-07-31')).net_pay).toBe('9000.00');
});

test('HRM-059 HR can read the departure while settlement amounts stay private', async ({ context, browser }) => {
  const person = await employee(context);
  const recorded = (await data(await api(context, admin, `/employees/${person.id}/termination`, 'POST', {
    termination_date: '2027-01-15', termination_type: 'contract_end', other_earnings_amount: 100,
  }), 201)).employee_termination;
  expect(Number(recorded.final_settlement_amount)).toBeGreaterThan(100);

  const hr = await browser.newContext({ baseURL: process.env.QA_BASE_URL, storageState: { cookies: [], origins: [] } });
  try {
    const page = await hr.newPage();
    await login(page, 'A.hr_manager');
    const history = (await data(await api(hr, 'A.hr_manager', `/employee-terminations?employee_id=${person.id}`), 200)).employee_terminations;
    expect(history).toHaveLength(1);
    expect(history[0]).toMatchObject({ id: recorded.id, termination_date: '2027-01-15' });
    for (const field of ['basic_salary', 'final_settlement_amount', 'payment_reference', 'calculation_snapshot']) {
      expect(history[0]).not.toHaveProperty(field);
    }

    await page.goto(`/employees/${person.id}`);
    const settlement = page.locator('.termination-panel');
    await expect(settlement.getByRole('heading', { name: 'Termination and Final Settlement' })).toBeVisible();
    await expect(settlement.getByRole('cell', { name: '2027-01-15', exact: true })).toBeVisible();
    await expect(settlement.getByRole('columnheader', { name: 'Final settlement', exact: true })).toHaveCount(0);
  } finally {
    await hr.close();
  }
});
