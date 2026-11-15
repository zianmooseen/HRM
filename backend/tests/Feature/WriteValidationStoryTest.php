<?php

namespace Tests\Feature;

use App\Models\LeaveType;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class WriteValidationStoryTest extends StoryTestCase
{
    // 1. Supply a valid baseline. 2. Invalidate one field. 3. Verify rejection and no writes.
    #[DataProvider('invalidWrites')]
    public function test_invalid_write_is_rejected_without_partial_business_changes(string $kind, string $field, mixed $value): void
    {
        $employee = $this->employee->id;
        $cases = $this->writeCases();
        [$method, $url, $payload] = $cases[$kind];
        data_set($payload, $field, $value);
        $tables = ['employees', 'attendance_records', 'leave_requests', 'employee_leave_balances', 'onboarding_templates',
            'onboarding_template_tasks', 'salary_components', 'payroll_periods', 'temporary_workers', 'public_holidays',
            'employee_terminations', 'company_compliance_settings', 'mohre_establishments', 'attendance_correction_requests', 'audit_logs'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
        $employeeBefore = (array) DB::table('employees')->find($employee);
        $this->json($method, $url, $payload)->assertUnprocessable()->assertJsonPath('success', false)->assertJsonValidationErrors($field);
        foreach ($before as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $this->assertSame($employeeBefore, (array) DB::table('employees')->find($employee));
    }

    public static function invalidWrites(): iterable
    {
        $cases = [
            'ORG-003' => ['company', ['country' => ['UAE', ''], 'default_currency' => ['AE', 'AAAA'], 'timezone' => [null, ''], 'status' => ['unknown']]],
            'BAL-010' => ['balance', ['leave_year' => [2019, 2101, 'bad'], 'opening_balance' => [-1, 'bad'], 'accrued_days' => [-1, 1000]]],
            'COR-009' => ['correction', ['date' => ['bad'], 'requested_check_in' => ['25:00'], 'requested_check_out' => ['08:00'], 'requested_break_minutes' => [-1], 'reason' => ['', null]]],
            'EMP-003' => ['employee', ['first_name' => [null, '', [], str_repeat('a', 256)], 'last_name' => [null, '', []], 'employee_code' => [null, '', str_repeat('x', 51)], 'status' => [null, 'unknown']]],
            'EMP-009' => ['employee', ['date_of_birth' => ['tomorrow', 'bad-date'], 'contract_end_date' => ['not-a-date']]],
            'GOV-007' => ['employee', ['bank_iban' => ['AE123', 'GB82WEST12345698765432', 'AE120420000000001234567']]],
            'ATT-005' => ['attendance', ['check_in' => ['25:00', 'noon'], 'check_out' => ['08:00', '25:00']]],
            'ATT-006' => ['attendance', ['break_minutes' => [-1, 1441, 'bad']]],
            'ATT-010' => ['attendance', ['source' => ['forged-source', null], 'status' => ['unknown']]],
            'LEAVE-003' => ['leave', ['start_date' => ['not-a-date', null], 'end_date' => ['2026-11-19', null]]],
            'ONB-002' => ['template', ['name' => ['', null], 'tasks' => [[], 'bad'], 'tasks.0.title' => ['', null], 'tasks.0.task_type' => ['unknown'], 'tasks.0.due_days_after_start' => [-1, 366]]],
            'PAY-003' => ['salary', ['code' => ['', str_repeat('x', 51)], 'name' => [null], 'type' => ['unknown'], 'status' => ['unknown']]],
            'PAY-005' => ['payroll', ['period_start' => [null, 'bad'], 'period_end' => ['2026-10-31'], 'pay_date' => ['2026-11-29'], 'payroll_due_date' => ['2026-11-29']]],
            'TEMP-005' => ['worker', ['name' => [null, ''], 'rate' => [0, -1, '1.001', '10000000', 'bad'], 'wage_basis' => ['weekly'], 'status' => ['unknown']]],
            'CAL-004' => ['holiday', ['name' => [null, ''], 'holiday_date' => ['bad', null]]],
            'SERVICE-006' => ['termination', ['termination_date' => ['bad'], 'last_working_date' => ['2026-11-15'], 'termination_type' => ['unknown'], 'deductions_amount' => [-1]]],
            'COMP-005' => ['settings', ['payroll_day_divisor' => ['unknown', null], 'annual_leave_accrual_method' => ['unknown'], 'sick_leave_notification_days' => [-1, 31]]],
            'GOV-004' => ['establishment', ['establishment_name' => [null, ''], 'mohre_establishment_number' => [null], 'status' => ['unknown'], 'wps_required' => ['unknown']]],
        ];
        foreach ($cases as $story => [$kind, $fields]) {
            foreach ($fields as $field => $values) {
                foreach ($values as $index => $value) {
                    yield "{$story} {$field} variant {$index}" => [$kind, $field, $value];
                }
            }
        }
    }

    private function writeCases(): array
    {
        $employee = $this->employee->id;

        return [
            'company' => ['PUT', '/api/company', ['name' => 'Fixture', 'country' => 'AE', 'default_currency' => 'AED', 'timezone' => 'Asia/Dubai', 'status' => 'active', 'emiratisation_category' => 'not_applicable']],
            'balance' => ['POST', '/api/leave-balances', ['employee_id' => $employee, 'leave_type_id' => LeaveType::where('code', 'annual_leave')->value('id'), 'leave_year' => 2026, 'opening_balance' => 0, 'accrued_days' => 30, 'carried_forward_days' => 0, 'adjusted_days' => 0]],
            'correction' => ['POST', '/api/attendance-correction-requests', ['employee_id' => $employee, 'date' => '2026-11-10', 'correction_type' => 'wrong_time', 'requested_check_in' => '09:00', 'requested_check_out' => '18:00', 'requested_status' => 'present', 'reason' => 'Synthetic correction']],
            'employee' => ['POST', '/api/employees', $this->employeePayload()],
            'attendance' => ['POST', '/api/attendance-records', ['employee_id' => $employee, 'date' => '2026-11-10', 'check_in' => '09:00', 'check_out' => '18:00', 'status' => 'present', 'source' => 'manual']],
            'leave' => ['POST', '/api/leave-requests', $this->leavePayload()],
            'template' => ['POST', '/api/onboarding-templates', ['name' => 'Fixture', 'tasks' => [['title' => 'Review', 'task_type' => 'hr_review']]]],
            'salary' => ['POST', '/api/salary-components', ['code' => 'TEST', 'name' => 'Test', 'type' => 'earning', 'status' => 'active']],
            'payroll' => ['POST', '/api/payroll-periods', ['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'pay_date' => '2026-12-01']],
            'worker' => ['POST', '/api/temporary-workers', ['name' => 'Worker', 'branch_id' => $this->branch->id, 'wage_basis' => 'hourly', 'rate' => '25', 'status' => 'active']],
            'holiday' => ['POST', '/api/public-holidays', ['name' => 'Fixture holiday', 'holiday_date' => '2026-12-02', 'paid' => true, 'source' => 'manual', 'status' => 'active']],
            'termination' => ['POST', "/api/employees/{$employee}/termination", ['termination_date' => '2026-11-14', 'termination_type' => 'contract_end']],
            'settings' => ['PUT', '/api/compliance/settings', ['payroll_day_divisor' => 'calendar_30', 'annual_leave_accrual_method' => 'monthly', 'sick_leave_notification_days' => 3]],
            'establishment' => ['POST', '/api/mohre-establishments', ['establishment_name' => 'Fixture', 'mohre_establishment_number' => 'FIXTURE', 'status' => 'active', 'wps_required' => true]],
        ];
    }

    #[DataProvider('validKinds')]
    public function test_valid_write_baselines_are_accepted(string $kind): void
    {
        [$method, $url, $payload] = $this->writeCases()[$kind];
        $this->json($method, $url, $payload)->assertStatus(in_array($kind, ['settings', 'company', 'balance'], true) ? 200 : 201)->assertJsonPath('success', true);
    }

    public static function validKinds(): iterable
    {
        foreach (['EMP-001' => 'employee', 'ATT-001' => 'attendance', 'LEAVE-001' => 'leave', 'ONB-001' => 'template',
            'PAY-001' => 'salary', 'PAY-004' => 'payroll', 'TEMP-001' => 'worker', 'CAL-001' => 'holiday',
            'SERVICE-004' => 'termination', 'COMP-002' => 'settings', 'GOV-004' => 'establishment', 'ORG-002' => 'company', 'BAL-001' => 'balance', 'COR-001' => 'correction'] as $story => $kind) {
            yield $story.' valid '.$kind => [$kind];
        }
    }
}
