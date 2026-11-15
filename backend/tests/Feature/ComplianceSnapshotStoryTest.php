<?php

namespace Tests\Feature;

use App\Models\LeavePayCalculationItem;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\LegalRuleItem;
use App\Models\LegalRuleSet;
use Tests\Support\StoryTestCase;

class ComplianceSnapshotStoryTest extends StoryTestCase
{
    private function sick(array $extra = []): LeaveRequest
    {
        return LeaveRequest::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => LeaveType::where('code', 'sick_leave')->value('id'), 'start_date' => '2026-11-01',
            'end_date' => '2026-11-01', 'total_days' => 1, 'working_days' => 1, 'status' => 'pending',
            'requested_by' => $this->actor->id, 'medical_certificate_document_id' => 123, ...$extra]);
    }

    public function test_sick_preview_counts_only_approved_usage_in_same_year(): void
    {
        $this->sick(['status' => 'approved', 'working_days' => 10, 'start_date' => '2026-02-01']);
        $this->sick(['status' => 'rejected', 'working_days' => 30, 'start_date' => '2026-03-01']);
        $this->sick(['status' => 'pending', 'working_days' => 20, 'start_date' => '2026-04-01']);
        $this->sick(['status' => 'approved', 'working_days' => 80, 'start_date' => '2025-04-01']);
        $request = $this->sick(['working_days' => 20]);
        $this->getJson('/api/leave-requests/'.$request->id.'/sick-pay')->assertOk()
            ->assertJsonPath('data.calculation.previously_used_days', 10)
            ->assertJsonPath('data.calculation.items.0.days', 5)
            ->assertJsonPath('data.calculation.items.1.days', 15);
    }

    public function test_saved_sick_calculation_snapshot_survives_later_rule_changes(): void
    {
        $request = $this->sick();
        $this->postJson('/api/leave-requests/'.$request->id.'/approve')->assertOk();
        $before = LeavePayCalculationItem::firstOrFail()->getRawOriginal();
        LegalRuleItem::where('rule_key', 'sick_leave.full_pay_days')->update(['value_json' => json_encode(['value' => 30])]);
        $this->assertSame($before, LeavePayCalculationItem::firstOrFail()->getRawOriginal());
        $this->getJson('/api/leave-requests/'.$request->id)->assertOk()->assertJsonPath('data.leave_request.pay_calculation_items.0.days', '1.00');
    }

    public function test_missing_legal_rules_block_compliance_setting_initialization(): void
    {
        LegalRuleSet::query()->update(['status' => 'inactive']);
        $this->getJson('/api/compliance/settings')->assertUnprocessable();
        $this->assertDatabaseCount('company_compliance_settings', 0);
    }

    public function test_future_rule_version_must_not_replace_current_effective_rules(): void
    {
        $current = LegalRuleSet::where('status', 'active')->firstOrFail();
        LegalRuleSet::create(['country_code' => 'AE', 'jurisdiction' => 'UAE_PRIVATE_SECTOR', 'name' => 'Future fixture',
            'version' => '2050.1', 'effective_from' => '2050-01-01', 'status' => 'active']);
        $this->getJson('/api/compliance/legal-rules')->assertOk()->assertJsonPath('data.legal_rule_set.id', $current->id);
    }

    public function test_gratuity_rejects_nonpositive_salary_and_uses_basic_rather_than_package(): void
    {
        $this->employee->update(['basic_salary' => 0]);
        $this->postJson('/api/compliance/gratuity', ['employee_id' => $this->employee->id, 'termination_date' => '2026-11-14'])->assertUnprocessable();
        $this->employee->update(['basic_salary' => 3000, 'monthly_salary' => 9000]);
        $this->postJson('/api/compliance/gratuity', ['employee_id' => $this->employee->id, 'termination_date' => '2026-11-14'])->assertOk()
            ->assertJsonPath('data.gratuity.daily_wage', 100);
    }
}
