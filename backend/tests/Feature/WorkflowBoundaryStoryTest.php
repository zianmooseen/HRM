<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeOnboardingTask;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestStatusEvent;
use App\Models\LeaveType;
use App\Models\OnboardingTemplate;
use App\Services\Leave\AnnualLeaveAccrualService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class WorkflowBoundaryStoryTest extends StoryTestCase
{
    public function test_onboarding_duplicate_start_and_foreign_template_do_not_create_tasks(): void
    {
        $foreign = Company::create(['name' => 'Foreign']);
        $template = OnboardingTemplate::create(['company_id' => $foreign->id, 'name' => 'Foreign', 'status' => 'active']);
        $template->tasks()->create(['title' => 'Review', 'task_type' => 'hr_review', 'required' => true]);
        $path = '/api/employees/'.$this->employee->id.'/onboarding/start';
        $this->postJson($path, ['onboarding_template_id' => $template->id])->assertNotFound();
        $this->assertDatabaseCount('employee_onboarding_cases', 0);
        $template->update(['company_id' => $this->company->id]);
        $this->postJson($path, ['onboarding_template_id' => $template->id])->assertCreated();
        $this->postJson($path, ['onboarding_template_id' => $template->id])->assertUnprocessable();
        $this->assertDatabaseCount('employee_onboarding_cases', 1);
        $this->assertDatabaseCount('employee_onboarding_tasks', 1);
        // Template edits cannot mutate the instantiated task snapshot.
        $template->tasks()->first()->update(['title' => 'New template wording']);
        $this->assertDatabaseHas('employee_onboarding_tasks', ['title' => 'Review']);
    }

    public function test_onboarding_required_task_blocks_activation_then_explicit_skip_allows_it(): void
    {
        $template = OnboardingTemplate::create(['company_id' => $this->company->id, 'name' => 'Standard', 'status' => 'active']);
        $template->tasks()->create(['title' => 'Review', 'task_type' => 'hr_review', 'required' => true]);
        $case = $this->postJson('/api/employees/'.$this->employee->id.'/onboarding/start', ['onboarding_template_id' => $template->id])->assertCreated()->json('data.onboarding_case.id');
        $task = EmployeeOnboardingTask::firstOrFail();
        $this->postJson('/api/onboarding-cases/'.$case.'/complete')->assertUnprocessable();
        $this->assertSame('onboarding', $this->employee->fresh()->status);
        $this->postJson('/api/onboarding-tasks/'.$task->id, ['status' => 'skipped'])->assertOk();
        $this->postJson('/api/onboarding-cases/'.$case.'/complete')->assertOk();
        $this->assertSame('active', $this->employee->fresh()->status);
    }

    public function test_annual_accrual_repeat_does_not_double_entitlement_or_erase_adjustments(): void
    {
        $type = LeaveType::where('code', 'annual_leave')->firstOrFail();
        $balance = EmployeeLeaveBalance::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => $type->id, 'leave_year' => 2026, 'opening_balance' => 4, 'accrued_days' => 0,
            'carried_forward_days' => 2, 'adjusted_days' => 1, 'used_days' => 0, 'pending_days' => 0, 'encashed_days' => 0, 'closing_balance' => 7]);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/leave-balances/accrue-annual', ['employee_id' => $this->employee->id, 'leave_year' => 2026, 'accrual_date' => '2026-11-14'])->assertOk();
        }
        $this->assertDatabaseCount('employee_leave_balances', 1);
        $this->assertEquals(30, $balance->fresh()->accrued_days);
        $this->assertEquals(37, $balance->fresh()->closing_balance);
        $this->assertEquals(1, $balance->fresh()->adjusted_days);
    }

    #[DataProvider('accrualDates')]
    public function test_annual_entitlement_boundaries(string $hire, string $asOf, float $expected): void
    {
        $this->employee->update(['hire_date' => $hire]);
        $result = app(AnnualLeaveAccrualService::class)->entitlementDays($this->employee->fresh(), CarbonImmutable::parse($asOf));
        $this->assertEquals($expected, $result);
    }

    public static function accrualDates(): array
    {
        // Exactly six months is deliberately excluded pending the documented policy wording decision.
        return ['BAL-003 under six months' => ['2026-06-01', '2026-11-30', 0],
            'BAL-005 eleven months' => ['2025-12-01', '2026-11-01', 22],
            'BAL-005 twelve months' => ['2025-11-01', '2026-11-01', 30]];
    }

    public function test_leave_repeated_decisions_preserve_balances_history_and_calculation_items(): void
    {
        $id = $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve', ['approval_note' => 'Verified'])->assertOk();
        $balance = EmployeeLeaveBalance::firstOrFail()->getRawOriginal();
        $events = LeaveRequestStatusEvent::count();
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertUnprocessable();
        $this->postJson('/api/leave-requests/'.$id.'/reject', ['rejection_reason' => 'Invalid repeated transition'])->assertUnprocessable();
        $this->assertSame($balance, EmployeeLeaveBalance::firstOrFail()->getRawOriginal());
        $this->assertSame($events, LeaveRequestStatusEvent::count());
        $this->assertSame('approved', LeaveRequest::findOrFail($id)->status);
    }

    public function test_single_day_preview_matches_created_leave(): void
    {
        $payload = $this->leavePayload(['end_date' => '2026-11-20']);
        $preview = $this->getJson('/api/leave-requests/day-count?'.http_build_query($payload))->assertOk()->json('data.calculation');
        $request = $this->postJson('/api/leave-requests', [...$payload, 'total_days' => 999, 'working_days' => 999])->assertCreated()->json('data.leave_request');
        $this->assertEquals(1, $request['total_days']);
        $this->assertEquals($preview['working_days'], $request['working_days']);
    }
}
