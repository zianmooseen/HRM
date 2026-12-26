<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeTermination;
use App\Models\PayrollPeriod;
use Illuminate\Support\Facades\Event;
use Tests\Support\StoryTestCase;

class PayrollSettlementBalanceTest extends StoryTestCase
{
    public function test_payroll_only_pays_the_outstanding_final_settlement(): void
    {
        [$termination, $period] = $this->fixture();
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->assertSame('600.00', $period->payslips()->firstOrFail()->net_pay);
        $this->postJson('/api/payroll-periods/'.$period->id.'/approve')->assertOk();
        $this->assertSame('1000.00', $termination->fresh()->paid_amount);
        $this->assertSame('paid', $termination->fresh()->status);
    }

    public function test_a_manual_payment_after_generation_requires_regenerating_the_draft(): void
    {
        [$termination, $period] = $this->fixture();
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->postJson('/api/employee-terminations/'.$termination->id.'/mark-paid', ['paid_amount' => 700])->assertOk();
        $this->postJson('/api/payroll-periods/'.$period->id.'/approve')->assertConflict();
        $this->assertSame('processed', $period->fresh()->status);
        $this->assertSame('draft', $period->payslips()->firstOrFail()->status);
        $this->assertSame('700.00', $termination->fresh()->paid_amount);
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->assertSame('300.00', $period->payslips()->firstOrFail()->net_pay);
    }

    public function test_failed_manual_payment_audit_rolls_back_the_payment(): void
    {
        [$termination] = $this->fixture();
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, fn () => throw new \RuntimeException('Synthetic audit failure'));
        try {
            $this->postJson('/api/employee-terminations/'.$termination->id.'/mark-paid', ['paid_amount' => 700])->assertInternalServerError();
        } finally {
            Event::forget($event);
        }
        $this->assertSame('400.00', $termination->fresh()->paid_amount);
    }

    public function test_paid_payroll_settlement_cannot_be_reopened_or_audited_twice(): void
    {
        [$termination, $period] = $this->fixture();
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->postJson('/api/payroll-periods/'.$period->id.'/approve')->assertOk();
        $payment = '/api/employee-terminations/'.$termination->id.'/mark-paid';
        $this->postJson($payment, ['paid_amount' => 400])->assertConflict();
        $this->postJson($payment, ['paid_amount' => 1000, 'payment_reference' => 'payroll_period:'.$period->id])->assertOk()
            ->assertJsonPath('data.employee_termination.status', 'paid');
        $this->postJson($payment, ['paid_amount' => 1000, 'payment_reference' => 'different'])->assertConflict();
        $this->assertSame('1000.00', $termination->fresh()->paid_amount);
        $this->assertSame(1, AuditLog::query()->where('action', 'employee_termination.paid')->count());
    }

    public function test_over_deducted_settlement_cannot_terminate_the_employee(): void
    {
        $this->employee->update(['hire_date' => '2026-11-01']);
        $this->postJson('/api/employees/'.$this->employee->id.'/termination', [
            'termination_date' => '2026-11-10', 'termination_type' => 'contract_end', 'deductions_amount' => '100.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('deductions_amount');

        $this->assertSame('active', $this->employee->fresh()->status);
        $this->assertDatabaseCount('employee_terminations', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'employee_termination.created']);
    }

    public function test_legacy_over_deducted_settlement_blocks_generation_before_it_creates_a_draft(): void
    {
        [$termination, $period] = $this->fixture();
        $this->employee->update(['basic_salary' => 9000]);
        $termination->update(['other_earnings_amount' => 0, 'deductions_amount' => 100,
            'final_settlement_amount' => 0, 'paid_amount' => 0, 'status' => 'draft']);

        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertUnprocessable()->assertJsonValidationErrors('payroll');
        $this->assertSame('draft', $period->fresh()->status);
        $this->assertSame(0, $period->payslips()->count());
    }

    public function test_repeated_termination_creates_only_one_payable_record(): void
    {
        $url = '/api/employees/'.$this->employee->id.'/termination';
        $payload = ['termination_date' => '2026-11-10', 'termination_type' => 'contract_end'];
        $this->postJson($url, $payload)->assertCreated();
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseCount('employee_terminations', 1);
        $this->assertSame(1, AuditLog::query()->where('action', 'employee_termination.created')->count());
    }

    public function test_termination_history_is_employee_scoped_and_redacts_financial_fields(): void
    {
        [$own] = $this->fixture();
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Scoped', 'code' => 'SCOPED']);
        $this->employee->update(['department_id' => $department->id]);
        $other = Employee::create(['company_id' => $this->company->id, 'employee_code' => 'OUTSIDE',
            'first_name' => 'Other', 'last_name' => 'Synthetic', 'display_name' => 'Other Synthetic', 'status' => 'terminated']);
        $other->terminations()->create($own->replicate(['employee_id'])->getAttributes());
        $this->signIn('department_manager', 'department', ['department_id' => $department->id]);

        $this->getJson('/api/employee-terminations')->assertOk()->assertJsonCount(1, 'data.employee_terminations')
            ->assertJsonPath('data.employee_terminations.0.id', $own->id)
            ->assertJsonMissingPath('data.employee_terminations.0.basic_salary')
            ->assertJsonMissingPath('data.employee_terminations.0.final_settlement_amount')
            ->assertJsonMissingPath('data.employee_terminations.0.payment_reference')
            ->assertJsonMissingPath('data.employee_terminations.0.calculation_snapshot');
    }

    public function test_hr_can_record_a_departure_without_reading_or_overriding_settlement_amounts(): void
    {
        $this->signIn('hr_manager');
        $url = '/api/employees/'.$this->employee->id.'/termination';
        $payload = ['termination_date' => '2026-11-10', 'termination_type' => 'contract_end'];
        $this->postJson($url, [...$payload, 'basic_salary' => 0])->assertForbidden();
        $this->assertSame(0, $this->employee->terminations()->count());
        $this->postJson($url, $payload)->assertCreated()
            ->assertJsonMissingPath('data.employee_termination.final_settlement_amount');

        $this->signIn('payroll_manager');
        $this->getJson('/api/employee-terminations')->assertOk()
            ->assertJsonPath('data.employee_terminations.0.basic_salary', '9000.00');
    }

    public function test_settlement_deductions_can_equal_settlement_earnings(): void
    {
        $this->employee->update(['hire_date' => '2026-11-01']);
        $this->postJson('/api/employees/'.$this->employee->id.'/termination', [
            'termination_date' => '2026-11-10', 'termination_type' => 'contract_end',
            'other_earnings_amount' => '100.00', 'deductions_amount' => '100.00',
        ])->assertCreated()->assertJsonPath('data.employee_termination.final_settlement_amount', '0.00');
    }

    private function fixture(): array
    {
        $this->employee->update(['status' => 'terminated', 'basic_salary' => 0]);
        $termination = $this->employee->terminations()->create(['company_id' => $this->company->id, 'termination_date' => '2026-11-10',
            'last_working_date' => '2026-11-10', 'basic_salary' => 0, 'other_earnings_amount' => 1000,
            'final_settlement_amount' => 1000, 'paid_amount' => 400, 'status' => 'partially_paid', 'calculation_snapshot_json' => []]);
        $period = $this->company->payrollPeriods()->create(['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);

        return [$termination, $period];
    }
}
