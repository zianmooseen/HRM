<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeavePayCalculationItem;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Services\Payroll\PayrollCalculator;
use Mockery;
use Tests\Support\StoryTestCase;

class PayrollBoundaryStoryTest extends StoryTestCase
{
    private function period(): PayrollPeriod
    {
        return PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);
    }

    public function test_rerun_replaces_draft_slips_without_duplicate_items_and_excludes_drafts(): void
    {
        Employee::create(['company_id' => $this->company->id, 'employee_code' => 'DRAFT', 'first_name' => 'Draft', 'last_name' => 'Fixture', 'display_name' => 'Synthetic payroll fixture', 'status' => 'draft', 'basic_salary' => 99999]);
        $period = $this->period();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
            $this->assertDatabaseCount('payslips', 1);
            $slip = Payslip::firstOrFail();
            $this->assertSame($this->employee->id, $slip->employee_id);
            $this->assertEquals(9000, $slip->gross_pay);
            $this->assertEquals(9000, $slip->net_pay);
            $this->assertSame(1, $slip->items()->count());
        }
        $this->assertDatabaseCount('payslip_items', 1);
    }

    public function test_mid_run_calculation_failure_rolls_back_prior_slip_deletion_and_new_slips(): void
    {
        Employee::create(['company_id' => $this->company->id, 'employee_code' => 'SECOND', 'first_name' => 'Second', 'last_name' => 'Fixture', 'display_name' => 'Synthetic payroll fixture', 'status' => 'active', 'basic_salary' => 5000]);
        $period = $this->period();
        $old = Payslip::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'payroll_period_id' => $period->id,
            'gross_pay' => 123, 'total_deductions' => 0, 'net_pay' => 123, 'status' => 'draft']);
        $old->items()->create(['type' => 'earning', 'label' => 'Original', 'amount' => 123]);
        $mock = Mockery::mock(PayrollCalculator::class);
        $mock->shouldReceive('calculateEmployee')->once()->ordered()->andReturn(['gross_pay' => 9000, 'total_deductions' => 0, 'net_pay' => 9000,
            'snapshot' => ['fixture' => true], 'items' => [['type' => 'earning', 'label' => 'Fixture wage', 'amount' => 9000]]]);
        $mock->shouldReceive('calculateEmployee')->once()->ordered()->andThrow(new \RuntimeException('Injected second employee calculation failure'));
        $this->app->instance(PayrollCalculator::class, $mock);
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertStatus(500);
        $this->assertDatabaseCount('payslips', 1);
        $this->assertDatabaseCount('payslip_items', 1);
        $this->assertEquals(123, $old->fresh()->net_pay);
        $this->assertSame('draft', $period->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'payroll_period.run']);
    }

    public function test_stored_approved_sick_leave_deduction_is_consumed_exactly_once(): void
    {
        $period = $this->period();
        $leave = LeaveRequest::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => LeaveType::where('code', 'sick_leave')->value('id'), 'start_date' => '2026-11-10',
            'end_date' => '2026-11-10', 'total_days' => 1, 'working_days' => 1, 'status' => 'approved', 'requested_by' => $this->actor->id]);
        LeavePayCalculationItem::create(['company_id' => $this->company->id, 'leave_request_id' => $leave->id,
            'employee_id' => $this->employee->id, 'leave_type_id' => $leave->leave_type_id, 'pay_tier' => 'half_pay', 'days' => 1,
            'pay_percentage' => 50, 'daily_wage' => 300, 'gross_pay_amount' => 150, 'deduction_amount' => 150,
            'calculation_basis' => 'fixture_daily_wage', 'rule_snapshot_json' => ['fixture' => true]]);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
            $slip = $period->payslips()->firstOrFail();
            $this->assertEquals(150, $slip->total_deductions);
            $this->assertEquals(8850, $slip->net_pay);
        }
        $other = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01',
            'period_end' => '2026-11-30', 'status' => 'draft']);
        $this->postJson('/api/payroll-periods/'.$other->id.'/run')->assertOk();
        $this->assertEquals(0, $other->payslips()->firstOrFail()->total_deductions);
    }
}
