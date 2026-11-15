<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class RoleAccessStoryTest extends StoryTestCase
{
    #[DataProvider('accessMatrix')]
    public function test_each_user_level_has_only_reviewed_module_access(string $level, string $path, int $expected): void
    {
        if (in_array($level, ['branch_manager', 'custom_role'], true)) {
            $role = Role::create(['name' => 'Synthetic '.$level, 'slug' => $level, 'company_id' => $this->company->id]);
            $role->permissions()->sync(Permission::whereIn('slug', $level === 'branch_manager'
                ? ['employees.view', 'attendance.view', 'leave.view'] : ['employees.view'])->pluck('id'));
        }
        $scope = match ($level) {
            'super_admin' => 'global', 'branch_manager' => 'branch', 'department_manager' => 'department', 'employee', 'unlinked_employee' => 'self', default => 'company'
        };
        $department = Department::create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'name' => 'Fixture team', 'code' => 'TEAM', 'status' => 'active']);
        $extra = $scope === 'branch' ? ['branch_id' => $this->branch->id] : ($scope === 'department' ? ['department_id' => $department->id] : []);
        $actor = $this->signIn($level === 'unlinked_employee' ? 'employee' : $level, $scope, $extra);
        if ($level === 'employee') {
            $this->employee->update(['user_id' => $actor->id]);
        }
        $response = $this->getJson('/api'.$path)->assertStatus($expected);
        if ($expected !== 404) {
            $response->assertJsonPath('success', $expected === 200);
        }
    }

    public static function accessMatrix(): iterable
    {
        $paths = ['/employees', '/attendance-records', '/leave-requests', '/payroll-periods', '/documents', '/audit-logs', '/temporary-workers', '/compliance/settings', '/platform/billing/plans', '/self/profile'];
        $allow = [
            'super_admin' => array_slice($paths, 0, 9),
            'company_admin' => array_slice($paths, 0, 8),
            'hr_manager' => ['/employees', '/attendance-records', '/leave-requests', '/documents', '/audit-logs'],
            'payroll_manager' => ['/employees', '/payroll-periods', '/audit-logs', '/temporary-workers'],
            'branch_manager' => ['/employees', '/attendance-records', '/leave-requests'],
            'department_manager' => ['/employees', '/leave-requests'],
            'employee' => ['/attendance-records', '/leave-requests', '/documents', '/self/profile'],
            'custom_role' => ['/employees'],
            'unlinked_employee' => [],
        ];
        foreach ($allow as $level => $allowed) {
            foreach ($paths as $path) {
                yield "SCOPE-005 {$level} {$path}" => [$level, $path, in_array($path, $allowed, true) ? 200 : ($path === '/self/profile' ? 404 : 403)];
            }
        }
    }

    public function test_custom_read_only_role_cannot_create_edit_or_delete_employee(): void
    {
        $role = Role::create(['name' => 'QA read only', 'slug' => 'qa_read_only', 'company_id' => $this->company->id]);
        $role->permissions()->sync(Permission::where('slug', 'employees.view')->pluck('id'));
        $this->signIn('qa_read_only');
        $this->getJson('/api/employees')->assertOk();
        $this->postJson('/api/employees', $this->employeePayload())->assertForbidden();
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload())->assertForbidden();
        $this->deleteJson('/api/employees/'.$this->employee->id)->assertForbidden();
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_employee_cannot_approve_leave_run_payroll_or_change_settings(): void
    {
        $id = $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated()->json('data.leave_request.id');
        $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $this->actor->id]);
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertForbidden();
        $this->postJson('/api/leave-requests/'.$id.'/reject', ['rejection_reason' => 'Forbidden action'])->assertForbidden();
        $this->postJson('/api/payroll-periods', ['period_start' => '2026-11-01', 'period_end' => '2026-11-30'])->assertForbidden();
        $this->putJson('/api/compliance/settings', ['payroll_day_divisor' => 'calendar_30', 'annual_leave_accrual_method' => 'monthly', 'sick_leave_notification_days' => 3])->assertForbidden();
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertDatabaseCount('payroll_periods', 0);
    }

    public function test_department_scope_cannot_read_another_departments_employee(): void
    {
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Allowed', 'code' => 'A', 'status' => 'active']);
        $this->signIn('department_manager', 'department', ['department_id' => $department->id]);
        $this->getJson('/api/employees/'.$this->employee->id)->assertNotFound();
    }

    public function test_branch_role_does_not_gain_employee_access_outside_assigned_branch(): void
    {
        $role = Role::create(['name' => 'Fixture branch manager', 'slug' => 'branch_manager', 'company_id' => $this->company->id]);
        $role->permissions()->sync(Permission::where('slug', 'employees.view')->pluck('id'));
        $other = Branch::create(['company_id' => $this->company->id, 'name' => 'Other office', 'code' => 'OTHER', 'status' => 'active']);
        $this->employee->update(['branch_id' => $other->id]);
        $this->signIn('branch_manager', 'branch', ['branch_id' => $this->branch->id]);
        $this->getJson('/api/employees/'.$this->employee->id)->assertNotFound();
    }

    public function test_permission_revocation_applies_on_the_next_fresh_authenticated_request(): void
    {
        $this->signIn('hr_manager');
        $this->getJson('/api/employees')->assertOk();
        Role::where('slug', 'hr_manager')->firstOrFail()->permissions()->detach(Permission::where('slug', 'employees.view')->value('id'));
        Sanctum::actingAs(User::findOrFail($this->actor->id));
        $this->getJson('/api/employees')->assertForbidden();
    }
}
