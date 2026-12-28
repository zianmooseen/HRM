import { test, expect, api, budget } from '../support/fixtures.js';
import { randomUUID } from 'node:crypto';

test('HRM-019 conflicting correction decisions change attendance at most once', async ({ context }) => {
  // Leave headroom for preceding browser traffic before starting the concurrent decisions.
  await budget('A.admin', 8);
  const created = await api(context, 'A.admin', '/employees', 'POST', { employee_code: 'COR-RACE-' + randomUUID().slice(0, 8),
    first_name: 'Correction', last_name: 'Race', status: 'active', hire_date: '2024-01-01' });
  expect(created.status()).toBe(201);
  const employee = (await created.json()).data.employee;
  const submitted = await api(context, 'A.admin', '/attendance-correction-requests', 'POST', {
    employee_id: employee.id, date: '2027-01-05', correction_type: 'missed_check_in', requested_check_in: '08:00', requested_status: 'present', reason: 'QA correction race',
  });
  expect(submitted.status()).toBe(201);
  const correction = (await submitted.json()).data.attendance_correction_request;
  const responses = await Promise.all([
    api(context, 'A.admin', '/attendance-correction-requests/' + correction.id + '/approve', 'POST'),
    api(context, 'A.admin', '/attendance-correction-requests/' + correction.id + '/reject', 'POST', { rejection_reason: 'QA conflicting decision' }),
  ]);
  expect(responses.map(r => r.status()).sort()).toEqual([200, 422]);
  const rows = (await (await api(context, 'A.admin', '/attendance-correction-requests?employee_id=' + employee.id)).json()).data.attendance_correction_requests;
  expect(rows).toHaveLength(1);
  const result = rows[0]; expect(['approved', 'rejected']).toContain(result.status);
  const records = (await (await api(context, 'A.admin', '/attendance-records?employee_id=' + employee.id)).json()).data.attendance_records;
  expect(records).toHaveLength(result.status === 'approved' ? 1 : 0);
  if (records.length) { expect(records[0].employee_id).toBe(employee.id); expect(records[0].date).toBe('2027-01-05'); }
  expect((await api(context, 'A.admin', '/attendance-correction-requests/' + correction.id + '/approve', 'POST')).status()).toBe(422);
});
