<?php

namespace Tests\Feature;

use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeSalaryComponent;
use App\Models\LeaveType;
use App\Models\LegalRuleSet;
use App\Models\PayrollPeriod;
use App\Models\SalaryComponent;
use Tests\Support\StoryTestCase;

class CompanyPolicyStoryTest extends StoryTestCase
{
    // Confirmed user policy: reject negative take-home, no carry-forward, leave year starts January 1.
    private function balance(int $year, int $days, int $used = 0): EmployeeLeaveBalance
    {
        return EmployeeLeaveBalance::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => LeaveType::where('code', 'annual_leave')->value('id'), 'leave_year' => $year,
            'opening_balance' => 0, 'accrued_days' => $days, 'used_days' => $used, 'pending_days' => 0,
            'carried_forward_days' => 0, 'adjusted_days' => 0, 'encashed_days' => 0, 'closing_balance' => $days - $used]);
    }

    public function test_payroll_that_would_produce_negative_take_home_is_rejected_atomically(): void
    {
        $component = SalaryComponent::create(['company_id' => $this->company->id, 'code' => 'EXCESS', 'name' => 'Excess deduction',
            'type' => 'deduction', 'is_recurring' => true, 'status' => 'active']);
        EmployeeSalaryComponent::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'salary_component_id' => $component->id, 'amount' => 10000, 'effective_from' => '2026-11-01', 'status' => 'active']);
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertUnprocessable();
        $this->assertSame('draft', $period->fresh()->status);
        $this->assertDatabaseCount('payslips', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'payroll_period.run']);
    }

    public function test_disabled_carry_forward_rejects_manual_carry_forward_credit(): void
    {
        $this->putJson('/api/compliance/settings', ['payroll_day_divisor' => 'calendar_30', 'annual_leave_accrual_method' => 'manual',
            'sick_leave_notification_days' => 3, 'annual_leave_carry_forward_allowed' => false, 'annual_leave_max_carry_forward_days' => 0])->assertOk();
        $this->postJson('/api/leave-balances', ['employee_id' => $this->employee->id,
            'leave_type_id' => LeaveType::where('code', 'annual_leave')->value('id'), 'leave_year' => 2027,
            'opening_balance' => 0, 'accrued_days' => 30, 'carried_forward_days' => 5, 'adjusted_days' => 0])->assertUnprocessable();
        $this->assertDatabaseMissing('employee_leave_balances', ['leave_year' => 2027]);
    }

    public function test_january_first_uses_new_leave_year_without_reusing_prior_usage(): void
    {
        $old = $this->balance(2026, 30, 30);
        $new = $this->balance(2027, 30);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['start_date' => '2027-01-01', 'end_date' => '2027-01-01']))
            ->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertOk();
        $this->assertEquals(30, $old->fresh()->used_days);
        $this->assertEquals(1, $new->fresh()->used_days);
        $this->assertEquals(29, $new->fresh()->closing_balance);
        $this->assertEquals(0, $new->fresh()->carried_forward_days);
    }

    public function test_unused_prior_year_balance_cannot_fund_new_year_request(): void
    {
        $old = $this->balance(2026, 30);
        $new = $this->balance(2027, 1);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['start_date' => '2027-01-01', 'end_date' => '2027-01-04']))
            ->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertUnprocessable();
        $this->assertEquals(30, $old->fresh()->closing_balance);
        $this->assertEquals(0, $new->fresh()->used_days);
    }

    public function test_cross_year_leave_charges_each_year_only_for_its_own_dates(): void
    {
        $old = $this->balance(2026, 30);
        $new = $this->balance(2027, 30);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['start_date' => '2026-12-31', 'end_date' => '2027-01-01']))
            ->assertCreated()->assertJsonPath('data.leave_request.working_days', '2.00')->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertOk();
        $this->assertEquals(1, $old->fresh()->used_days);
        $this->assertEquals(1, $new->fresh()->used_days);
        $this->assertEquals(29, $old->fresh()->closing_balance);
        $this->assertEquals(29, $new->fresh()->closing_balance);
    }

    public function test_overlapping_effective_rule_versions_block_calculation_for_review(): void
    {
        LegalRuleSet::create(['country_code' => 'AE', 'jurisdiction' => 'UAE_PRIVATE_SECTOR',
            'name' => 'Overlapping fixture', 'version' => '2026.overlap', 'effective_from' => '2026-11-01', 'status' => 'active']);
        $this->postJson('/api/compliance/gratuity', ['employee_id' => $this->employee->id, 'termination_date' => '2026-11-14'])->assertUnprocessable();
        $this->assertDatabaseCount('employee_terminations', 0);
    }

    public function test_cross_year_approval_rejects_when_second_year_is_insufficient_without_spending_first_year(): void
    {
        $old = $this->balance(2026, 30);
        $new = $this->balance(2027, 1);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['start_date' => '2026-12-31', 'end_date' => '2027-01-04']))
            ->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertUnprocessable();
        $this->assertEquals(0, $old->fresh()->used_days);
        $this->assertEquals(0, $new->fresh()->used_days);
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'status' => 'pending']);
    }
}
