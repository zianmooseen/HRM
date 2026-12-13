<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalaryComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class EmployeeCompensationAuthorizationTest extends StoryTestCase
{
    public function test_authorized_admin_can_create_and_update_both_salary_fields(): void
    {
        $id = $this->postJson('/api/employees', $this->employeePayload(['basic_salary' => 0, 'monthly_salary' => 12000]))
            ->assertCreated()->assertJsonPath('data.employee.basic_salary', '0.00')->json('data.employee.id');
        $this->putJson('/api/employees/'.$id, $this->employeePayload(['version' => Employee::findOrFail($id)->version, 'basic_salary' => 9000, 'monthly_salary' => 13000]))->assertOk();
        $this->assertDatabaseHas('employees', ['id' => $id, 'basic_salary' => 9000, 'monthly_salary' => 13000]);
    }

    public function test_hr_can_create_without_salary_and_cannot_read_it(): void
    {
        $this->signIn('hr_manager');
        $id = $this->postJson('/api/employees', $this->employeePayload())->assertCreated()->assertJsonMissingPath('data.employee.basic_salary')
            ->assertJsonMissingPath('data.employee.monthly_salary')->json('data.employee.id');
        $this->assertNull(Employee::findOrFail($id)->basic_salary);
        $this->getJson('/api/employees/'.$this->employee->id)->assertOk()->assertJsonMissingPath('data.employee.basic_salary')->assertJsonMissingPath('data.employee.monthly_salary');
    }

    public static function restrictedPayloads(): array
    {
        return [
            'basic' => [['basic_salary' => 9000]], 'monthly' => [['monthly_salary' => 12000]],
            'null basic' => [['basic_salary' => null]], 'null monthly' => [['monthly_salary' => null]],
            'zero' => [['basic_salary' => 0]], 'string zero' => [['monthly_salary' => '0']],
            'array' => [['basic_salary' => ['value' => 9000]]],
            'nested' => [['compensation' => ['basic_salary' => 9000]]],
            'alternative package' => [['salary' => 9000]],
            'nested components' => [['salary_components' => [['amount' => 9000]]]],
        ];
    }

    #[DataProvider('restrictedPayloads')]
    public function test_unauthorized_explicit_compensation_is_rejected_without_partial_employee(array $extra): void
    {
        $this->signIn('hr_manager');
        $this->postJson('/api/employees', $this->employeePayload(['hire_date' => '2026-01-01', ...$extra]))
            ->assertForbidden()->assertExactJson(['success' => false, 'message' => 'You are not authorized to perform this action.']);
        $this->assertDatabaseMissing('employees', ['employee_code' => 'NEW']);
        $this->assertDatabaseCount('employee_service_periods', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'employee.created']);
    }

    #[DataProvider('restrictedPayloads')]
    public function test_unauthorized_update_cannot_clear_zero_or_wrap_salary(array $extra): void
    {
        $this->signIn('hr_manager');
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['version' => $this->employee->fresh()->version, 'employee_code' => 'FIXTURE', ...$extra]))->assertForbidden();
        $this->assertSame('9000.00', $this->employee->fresh()->basic_salary);
    }

    public function test_salary_permission_is_limited_to_its_branch_and_department(): void
    {
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'HR', 'code' => 'HR', 'status' => 'active']);
        $other = Branch::create(['company_id' => $this->company->id, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']);
        $this->signIn('hr_manager');
        $this->grant(['payroll.run', 'employees.view_salary'], 'branch', ['branch_id' => $this->branch->id]);
        $this->postJson('/api/employees', $this->employeePayload(['branch_id' => $this->branch->id, 'basic_salary' => 9000]))->assertCreated();
        $this->postJson('/api/employees', $this->employeePayload(['employee_code' => 'OUT', 'branch_id' => $other->id, 'basic_salary' => 9000]))->assertForbidden();
        $this->employee->update(['branch_id' => $other->id]);
        $this->getJson('/api/employees/'.$this->employee->id)->assertOk()->assertJsonMissingPath('data.employee.basic_salary');
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['version' => $this->employee->fresh()->version, 'employee_code' => 'FIXTURE', 'basic_salary' => 10000]))->assertForbidden();
        $this->signIn('hr_manager');
        $this->grant(['payroll.run'], 'department', ['department_id' => $department->id]);
        $this->postJson('/api/employees', $this->employeePayload(['employee_code' => 'DEPT', 'department_id' => $department->id, 'basic_salary' => 9000]))->assertCreated();
        $this->postJson('/api/employees', $this->employeePayload(['employee_code' => 'NO-DEPT', 'basic_salary' => 9000]))->assertForbidden();
    }

    public function test_employee_create_permission_itself_cannot_escape_department_scope(): void
    {
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'HR', 'code' => 'HR', 'status' => 'active']);
        $this->signIn('employee', 'self');
        $this->grant(['employees.create', 'payroll.run'], 'department', ['department_id' => $department->id]);
        $this->postJson('/api/employees', $this->employeePayload(['department_id' => $department->id, 'basic_salary' => 0]))->assertCreated();
        $this->postJson('/api/employees', $this->employeePayload(['employee_code' => 'ESCAPE']))->assertForbidden();
    }

    public function test_cross_company_salary_creation_is_rejected(): void
    {
        $other = Company::create(['name' => 'Other tenant']);
        $this->postJson('/api/employees', $this->employeePayload(['company_id' => $other->id, 'basic_salary' => 9000]))->assertUnprocessable();
        $this->assertDatabaseMissing('employees', ['employee_code' => 'NEW']);
    }

    public function test_rehire_cannot_be_used_to_assign_salary_without_payroll_permission(): void
    {
        $this->employee->update(['status' => 'terminated']);
        $this->signIn('hr_manager');
        $this->postJson('/api/employees/'.$this->employee->id.'/service-periods/rehire', ['start_date' => '2027-01-01', 'basic_salary' => 12000])->assertForbidden();
        $this->assertSame('9000.00', $this->employee->fresh()->basic_salary);
        $this->assertDatabaseCount('employee_service_periods', 0);
        $this->postJson('/api/employees/'.$this->employee->id.'/service-periods/rehire', ['start_date' => '2027-01-01'])->assertCreated();
        $this->assertSame('9000.00', $this->employee->fresh()->basic_salary);
    }

    public function test_employee_audit_snapshots_do_not_disclose_salary_to_hr(): void
    {
        $id = $this->postJson('/api/employees', $this->employeePayload(['basic_salary' => 9000, 'monthly_salary' => 12000]))->assertCreated()->json('data.employee.id');
        $log = AuditLog::where('auditable_type', Employee::class)->where('auditable_id', $id)->firstOrFail();
        $this->signIn('hr_manager');
        $this->getJson('/api/audit-logs/'.$log->id)->assertOk()->assertJsonMissingPath('data.audit_log.after.basic_salary')
            ->assertJsonMissingPath('data.audit_log.after.monthly_salary');
    }

    public function test_salary_component_creation_also_enforces_compensation_scope(): void
    {
        $other = Branch::create(['company_id' => $this->company->id, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']);
        $component = SalaryComponent::create(['company_id' => $this->company->id, 'name' => 'Allowance', 'code' => 'ALLOW', 'type' => 'earning', 'status' => 'active']);
        $this->signIn('hr_manager');
        $this->grant(['payroll.run'], 'branch', ['branch_id' => $this->branch->id]);
        $this->employee->update(['branch_id' => $other->id]);
        $this->postJson('/api/employee-salary-components', ['employee_id' => $this->employee->id, 'salary_component_id' => $component->id,
            'amount' => 500, 'effective_from' => '2026-11-01', 'status' => 'active'])->assertForbidden();
        $this->assertDatabaseCount('employee_salary_components', 0);
        $this->employee->update(['branch_id' => $this->branch->id]);
        $this->postJson('/api/employee-salary-components', ['employee_id' => $this->employee->id, 'salary_component_id' => $component->id,
            'amount' => 500, 'effective_from' => '2026-11-01', 'status' => 'active'])->assertCreated();
    }

    private function grant(array $permissions, string $scope, array $extra = []): void
    {
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Scoped compensation', 'slug' => 'compensation_'.Role::count()]);
        $role->permissions()->attach(Permission::whereIn('slug', $permissions)->pluck('id'));
        $this->actor->roles()->attach($role, ['company_id' => $this->company->id, 'scope' => $scope, ...$extra]);
        $this->actor->unsetRelation('roles');
    }
}
