<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Compliance\GratuityCalculator;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Tests\Support\StoryTestCase;

class QaAuthorizationWorkflowTest extends StoryTestCase
{
    public function test_valid_manager_relationship_is_persisted(): void
    {
        $manager = Employee::create(['company_id' => $this->company->id, 'employee_code' => 'QA-MGR', 'first_name' => 'QA', 'last_name' => 'Manager', 'display_name' => 'QA Manager', 'status' => 'active']);
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['version' => $this->employee->fresh()->version, 'employee_code' => $this->employee->employee_code, 'manager_employee_id' => $manager->id]))->assertOk();
        $this->assertSame($manager->id, $this->employee->fresh()->manager_employee_id);
    }

    public function test_manager_reads_direct_report_and_cannot_read_unrelated_department(): void
    {
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Allowed', 'code' => 'QA-ALLOW', 'status' => 'active']);
        $manager = $this->signIn('department_manager', 'department', ['department_id' => $department->id]);
        $managerRecord = Employee::create(['company_id' => $this->company->id, 'user_id' => $manager->id, 'department_id' => $department->id,
            'employee_code' => 'QA-MANAGER', 'first_name' => 'QA', 'last_name' => 'Manager', 'display_name' => 'QA Manager', 'status' => 'active']);
        $report = Employee::create(['company_id' => $this->company->id, 'department_id' => $department->id, 'manager_employee_id' => $managerRecord->id,
            'employee_code' => 'QA-REPORT', 'first_name' => 'QA', 'last_name' => 'Report', 'display_name' => 'QA Report', 'status' => 'active']);
        $this->getJson('/api/employees/'.$report->id)->assertOk()->assertJsonPath('data.employee.id', $report->id);
        $this->getJson('/api/employees/'.$this->employee->id)->assertNotFound();
    }

    public function test_department_manager_cannot_approve_unrelated_employees_leave(): void
    {
        $id = $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated()->json('data.leave_request.id');
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Unrelated', 'code' => 'QA-OTHER', 'status' => 'active']);
        $this->signIn('department_manager', 'department', ['department_id' => $department->id]);
        $response = $this->postJson('/api/leave-requests/'.$id.'/approve');
        $persisted = LeaveRequest::findOrFail($id)->status;
        $this->assertContains($response->status(), [403, 404], 'Outside-scope leave approval persisted state: '.$persisted);
        $this->assertSame('pending', $persisted);
    }

    public function test_department_manager_leave_list_excludes_unrelated_employees(): void
    {
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['reason' => 'QA private unrelated leave']))->assertCreated()->json('data.leave_request.id');
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Unrelated', 'code' => 'QA-OTHER', 'status' => 'active']);
        $this->signIn('department_manager', 'department', ['department_id' => $department->id]);
        $rows = $this->getJson('/api/leave-requests')->assertOk()->json('data.leave_requests');
        $this->assertNotContains($id, array_column($rows, 'id'), 'Unrelated leave data was returned to a department-scoped manager.');
    }

    public function test_payroll_clerk_cannot_change_subscription(): void
    {
        $this->signIn('payroll_manager');
        $this->postJson('/api/platform/billing/companies/'.$this->company->id.'/subscription', ['status' => 'active'])->assertForbidden();
        $this->assertDatabaseCount('company_subscriptions', 0);
    }

    public function test_forged_account_role_payload_never_grants_super_admin(): void
    {
        $id = $this->postJson('/api/employees/'.$this->employee->id.'/account', [
            'username' => 'qa.forged', 'email' => 'qa.forged@example.test', 'password' => 'Synthetic-fixture-only-123',
            'role' => 'super_admin', 'roles' => ['super_admin'], 'scope' => 'global',
        ])->assertCreated()->json('data.user.id');
        $user = User::findOrFail($id);
        $this->assertSame(['employee'], $user->roles()->pluck('slug')->all());
        Sanctum::actingAs($user);
        $this->getJson('/api/platform/clients')->assertForbidden();
    }

    public function test_onboarding_employee_cannot_change_salary(): void
    {
        $user = $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $user->id, 'status' => 'onboarding']);
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['version' => $this->employee->fresh()->version, 'status' => 'onboarding', 'basic_salary' => '99000.00']))->assertForbidden();
        $this->assertSame('9000.00', $this->employee->fresh()->basic_salary);
    }

    public function test_employee_cannot_edit_own_attendance(): void
    {
        $record = AttendanceRecord::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'date' => '2026-11-02', 'status' => 'absent', 'source' => 'manual']);
        $user = $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $user->id]);
        $this->putJson('/api/attendance-records/'.$record->id, ['employee_id' => $this->employee->id, 'date' => '2026-11-02', 'status' => 'present', 'source' => 'manual'])->assertForbidden();
        $this->assertSame('absent', $record->fresh()->status);
    }

    public function test_employee_crud_audit_captures_actor_target_action_and_timestamp(): void
    {
        $id = $this->postJson('/api/employees', $this->employeePayload())->assertCreated()->json('data.employee.id');
        $this->putJson('/api/employees/'.$id, $this->employeePayload(['version' => Employee::findOrFail($id)->version, 'phone' => 'QA phone']))->assertOk();
        $this->deleteJson('/api/employees/'.$id)->assertOk();
        $logs = AuditLog::where('auditable_type', Employee::class)->where('auditable_id', $id)->orderBy('id')->get();
        $this->assertSame(['employee.created', 'employee.updated', 'employee.deleted'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->actor->id, $log->actor_user_id);
            $this->assertSame($this->company->id, $log->company_id);
            $this->assertNotNull($log->created_at);
        }
    }

    public function test_unpaid_service_days_are_excluded_from_gratuity(): void
    {
        $start = CarbonImmutable::parse('2025-01-01');
        $result = app(GratuityCalculator::class)->calculate(['start_date' => $start->toDateString(),
            'end_date' => $start->addDays(399)->toDateString(), 'basic_salary' => '3000.00', 'unpaid_leave_days' => 35], []);
        $this->assertSame(365.0, $result['service_days']);
        $this->assertSame(2100.0, $result['gratuity_amount']);
    }
}
