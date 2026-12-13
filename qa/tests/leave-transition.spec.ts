import { test, expect, api, manifest } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test('HRM-010 conflicting leave decisions consume or release the reservation once', async ({ context }) => {
  const employeeResponse = await api(context, 'A.admin', '/employees', 'POST', {
    employee_code: 'LEAVE-RACE-' + randomUUID().slice(0, 8), first_name: 'Leave', last_name: 'Race',
    status: 'active', hire_date: '2024-01-01', basic_salary: 9000,
  });
  expect(employeeResponse.status()).toBe(201);
  const employee = (await employeeResponse.json()).data.employee;
  const submitted = await api(context, 'A.admin', '/leave-requests', 'POST', {
    employee_id: employee.id, leave_type_id: manifest.companies.A.leave_types.annual_leave,
    start_date: '2027-01-04', end_date: '2027-01-04', reason: 'QA transition race',
  });
  expect(submitted.status()).toBe(201);
  const leave = (await submitted.json()).data.leave_request;
  const responses = await Promise.all([
    api(context, 'A.admin', '/leave-requests/' + leave.id + '/approve', 'POST'),
    api(context, 'A.admin', '/leave-requests/' + leave.id + '/reject', 'POST', { rejection_reason: 'QA conflicting decision' }),
  ]);
  expect(responses.map(r => r.status()).sort()).toEqual([200, 422]);
  const persisted = (await (await api(context, 'A.admin', '/leave-requests/' + leave.id)).json()).data.leave_request;
  expect(['approved', 'rejected']).toContain(persisted.status);
  const balances = (await (await api(context, 'A.admin', '/leave-balances?employee_id=' + employee.id + '&leave_year=2027')).json()).data.leave_balances;
  const balance = balances.find((b: any) => b.leave_type_id === leave.leave_type_id);
  expect(Number(balance.pending_days)).toBe(0);
  expect(Number(balance.used_days)).toBe(persisted.status === 'approved' ? 1 : 0);
  const repeat = await api(context, 'A.admin', '/leave-requests/' + leave.id + '/approve', 'POST');
  expect(repeat.status()).toBe(422);
});
