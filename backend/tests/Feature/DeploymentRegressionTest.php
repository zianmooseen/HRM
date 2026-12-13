<?php

namespace Tests\Feature;

use App\Models\CompanyComplianceSetting;
use App\Models\Department;
use App\Models\EmployeeSalaryComponent;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\SalaryComponent;
use App\Services\Payroll\PayrollCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StoryTestCase;

class DeploymentRegressionTest extends StoryTestCase
{
    public function test_department_scope_allows_own_leave_and_denies_other_department_detail_and_rejection(): void
    {
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'HR', 'code' => 'HR', 'status' => 'active']);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated()->json('data.leave_request.id');
        $this->signIn('department_manager', 'department', ['department_id' => $department->id]);
        $this->getJson('/api/leave-requests/'.$id)->assertNotFound();
        $this->postJson('/api/leave-requests/'.$id.'/reject', ['rejection_reason' => 'Outside'])->assertNotFound();
        $this->assertSame('pending', LeaveRequest::findOrFail($id)->status);
        $this->employee->update(['department_id' => $department->id]);
        $this->getJson('/api/leave-requests')->assertOk()->assertJsonPath('data.leave_requests.0.id', $id);
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertOk();
    }

    public function test_rejected_leave_does_not_block_a_new_request_for_the_same_dates(): void
    {
        $id = $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/reject', ['rejection_reason' => 'Resubmit'])->assertOk();
        $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated();
    }

    public function test_unpaid_leave_crossing_payroll_boundary_only_deducts_this_period(): void
    {
        $type = LeaveType::where('code', 'unpaid_leave')->firstOrFail();
        LeaveRequest::create([...$this->leavePayload(), 'company_id' => $this->company->id, 'leave_type_id' => $type->id,
            'start_date' => '2026-10-30', 'end_date' => '2026-11-02', 'total_days' => 4, 'working_days' => 4,
            'status' => 'approved', 'requested_by' => $this->actor->id]);
        $this->assertSame(8400.0, $this->calculate('2026-11-01', '2026-11-30')['net_pay']);
    }

    public function test_february_full_month_is_not_prorated_and_actual_calendar_days_are_configurable(): void
    {
        $this->assertSame(9000.0, $this->calculate('2026-02-01', '2026-02-28')['net_pay']);
        CompanyComplianceSetting::create(['company_id' => $this->company->id, 'legal_rule_set_id' => DB::table('legal_rule_sets')->value('id'),
            'payroll_day_divisor' => 'actual_calendar_days', 'annual_leave_accrual_method' => 'monthly', 'sick_leave_notification_days' => 3]);
        $this->employee->update(['hire_date' => '2026-02-15']);
        $this->assertSame(4500.0, $this->calculate('2026-02-01', '2026-02-28')['net_pay']);
    }

    public function test_one_off_assignment_with_open_end_is_not_repeated_in_later_payroll(): void
    {
        $component = SalaryComponent::create(['company_id' => $this->company->id, 'code' => 'BONUS', 'name' => 'Bonus', 'type' => 'earning', 'is_recurring' => false, 'status' => 'active']);
        EmployeeSalaryComponent::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'salary_component_id' => $component->id, 'amount' => 500, 'effective_from' => '2026-11-01', 'status' => 'active']);
        $this->assertSame(9500.0, $this->calculate('2026-11-01', '2026-11-30')['net_pay']);
        $this->assertSame(9000.0, $this->calculate('2026-12-01', '2026-12-31')['net_pay']);
    }

    public function test_existing_client_rule_upgrade_corrects_defaults_and_preserves_custom_contributions(): void
    {
        $default = DB::table('emiratisation_rules')->where('category', 'large_50_plus')->first();
        DB::table('emiratisation_rules')->where('id', $default->id)->update(['contribution_amount_per_missing_citizen' => 96000]);
        $customId = DB::table('emiratisation_rules')->insertGetId([
            'legal_rule_set_id' => $default->legal_rule_set_id, 'category' => 'large_50_plus',
            'effective_from' => '2026-01-01', 'contribution_amount_per_missing_citizen' => 150000,
            'contribution_frequency' => 'annual', 'status' => 'inactive',
        ]);
        DB::table('legal_rule_items')->where('rule_key', 'emiratisation.contribution_amount_per_missing_citizen')
            ->update(['value_json' => json_encode(['value' => 96000])]);
        Schema::table('emiratisation_rules', fn ($table) => $table->dropColumn('cumulative_target_percent'));
        $migration = require database_path('migrations/client/2026_12_13_000000_add_emiratisation_cumulative_target.php');
        $migration->up();
        $this->assertEquals(10, DB::table('emiratisation_rules')->where('id', $default->id)->value('cumulative_target_percent'));
        $this->assertEquals(120000, DB::table('emiratisation_rules')->where('id', $default->id)->value('contribution_amount_per_missing_citizen'));
        $this->assertEquals(150000, DB::table('emiratisation_rules')->where('id', $customId)->value('contribution_amount_per_missing_citizen'));
        $item = DB::table('legal_rule_items')->where('rule_key', 'emiratisation.contribution_amount_per_missing_citizen')->value('value_json');
        $this->assertSame(120000, json_decode($item, true)['value']);
    }

    private function calculate(string $start, string $end): array
    {
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => $start, 'period_end' => $end, 'status' => 'draft']);

        return app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $period);
    }
}
