<?php

namespace Tests\Feature;

use App\Models\EmployeeOnboardingTask;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OnboardingTemplate;
use App\Models\PayrollPeriod;
use App\Models\PublicHoliday;
use App\Models\SalaryComponent;
use App\Models\WpsComplianceAlert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class AdditionalWorkflowStoryTest extends StoryTestCase
{
    public function test_authorized_salary_change_persists_and_is_audited(): void
    {
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['version' => $this->employee->fresh()->version, 'employee_code' => 'FIXTURE', 'status' => 'active', 'basic_salary' => 10000]))->assertOk();
        $this->assertEquals(10000, $this->employee->fresh()->basic_salary);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee.updated', 'company_id' => $this->company->id, 'actor_user_id' => $this->actor->id]);
    }

    #[DataProvider('taskStates')]
    public function test_onboarding_task_supported_states_and_completion_metadata(string $state): void
    {
        $template = OnboardingTemplate::create(['company_id' => $this->company->id, 'name' => 'Task states', 'status' => 'active']);
        $template->tasks()->create(['title' => 'Review', 'task_type' => 'hr_review', 'required' => true]);
        $this->postJson('/api/employees/'.$this->employee->id.'/onboarding/start', ['onboarding_template_id' => $template->id])->assertCreated();
        $task = EmployeeOnboardingTask::firstOrFail();
        $this->postJson('/api/onboarding-tasks/'.$task->id, ['status' => $state])->assertOk();
        $this->assertSame($state, $task->fresh()->status);
        $this->assertSame($state === 'completed', $task->fresh()->completed_at !== null);
        $this->assertSame($state === 'completed' ? $this->actor->id : null, $task->fresh()->completed_by);
    }

    public static function taskStates(): iterable
    {
        foreach (['pending', 'in_progress', 'blocked', 'completed', 'skipped', 'cancelled'] as $state) {
            yield 'ONB-006 '.$state => [$state];
        }
    }

    public function test_partial_attendance_never_fabricates_checkout(): void
    {
        $this->postJson('/api/attendance-records', ['employee_id' => $this->employee->id, 'date' => '2026-11-14', 'check_in' => '09:00', 'status' => 'present', 'source' => 'manual'])
            ->assertCreated()->assertJsonPath('data.attendance_record.check_out', null);
    }

    #[DataProvider('probationDates')]
    public function test_sick_probation_end_boundary_is_inclusive(string $date, string $tier): void
    {
        $this->employee->update(['probation_end_date' => '2026-11-14']);
        $leave = LeaveRequest::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => LeaveType::where('code', 'sick_leave')->value('id'), 'start_date' => $date, 'end_date' => $date,
            'total_days' => 1, 'working_days' => 1, 'status' => 'pending', 'requested_by' => $this->actor->id, 'medical_certificate_document_id' => 1]);
        $this->getJson('/api/leave-requests/'.$leave->id.'/sick-pay')->assertOk()->assertJsonPath('data.calculation.items.0.pay_tier', $tier);
    }

    public static function probationDates(): array
    {
        return ['SICK-008 before end' => ['2026-11-13', 'unpaid'], 'SICK-008 at end' => ['2026-11-14', 'unpaid'], 'SICK-008 after end' => ['2026-11-15', 'full_pay']];
    }

    public function test_salary_component_effective_dates_apply_only_to_overlapping_periods(): void
    {
        $component = SalaryComponent::create(['company_id' => $this->company->id, 'code' => 'ALLOW', 'name' => 'Fixture allowance', 'type' => 'earning', 'is_recurring' => true, 'status' => 'active']);
        $assignment = $this->postJson('/api/employee-salary-components', ['employee_id' => $this->employee->id, 'salary_component_id' => $component->id,
            'amount' => 1000, 'effective_from' => '2026-12-01', 'effective_to' => '2026-12-31', 'status' => 'active'])->assertCreated();
        foreach ([['2026-11-01', '2026-11-30', 9000], ['2026-12-01', '2026-12-31', 10000], ['2027-01-01', '2027-01-31', 9000]] as [$start, $end, $gross]) {
            $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => $start, 'period_end' => $end, 'status' => 'draft']);
            $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
            $this->assertEquals($gross, $period->payslips()->firstOrFail()->gross_pay);
        }
    }

    public function test_wps_deadline_monitor_retries_do_not_duplicate_active_alerts(): void
    {
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'pay_date' => '2026-10-01', 'status' => 'approved']);
        $this->artisan('wps:monitor-deadlines')->assertSuccessful();
        $count = WpsComplianceAlert::where('payroll_period_id', $period->id)->whereNull('resolved_at')->count();
        $this->assertGreaterThan(0, $count);
        $this->artisan('wps:monitor-deadlines')->assertSuccessful();
        $this->assertSame($count, WpsComplianceAlert::where('payroll_period_id', $period->id)->whereNull('resolved_at')->count());
    }

    public function test_empty_company_dashboard_contains_zero_counts_not_fabricated_records(): void
    {
        $this->employee->delete();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.dashboard.employee_counts.active', 0)
            ->assertJsonPath('data.dashboard.leave.pending_requests', 0);
    }

    public function test_csv_formula_prefix_is_escaped_in_public_holiday_export(): void
    {
        PublicHoliday::create(['company_id' => $this->company->id, 'name' => '=1+1', 'holiday_date' => '2026-12-02', 'paid' => true, 'source' => 'manual', 'status' => 'active']);
        $csv = $this->get('/api/compliance/reports/export?type=public_holidays')->assertOk()->streamedContent();
        $lines = preg_split('/\r?\n/', trim($csv));
        $header = str_getcsv($lines[0]);
        $row = str_getcsv($lines[1]);
        $name = $row[array_search('name', $header, true)];
        $this->assertNotSame('=1+1', $name);
        $this->assertStringStartsWith("'", $name);
    }

    public function test_invalid_billing_money_does_not_create_plan(): void
    {
        $this->signIn('super_admin', 'global');
        $this->postJson('/api/platform/billing/plans', ['name' => 'Fixture', 'code' => 'FIXTURE', 'billing_cycle' => 'monthly', 'price' => -1, 'currency' => 'AED', 'status' => 'active'])
            ->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->assertDatabaseCount('subscription_plans', 0);
    }
}
