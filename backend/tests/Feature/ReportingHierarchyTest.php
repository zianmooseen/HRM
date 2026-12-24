<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Services\Employees\ReportingHierarchy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\StoryTestCase;

class ReportingHierarchyTest extends StoryTestCase
{
    public function test_two_and_three_employee_cycles_are_rejected_with_field_error(): void
    {
        $b = $this->worker('B');
        $c = $this->worker('C');
        $this->assign($this->employee, $b->id)->assertOk();
        $this->assign($b, $this->employee->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
        $this->assign($b, $c->id)->assertOk();
        $this->assign($c, $this->employee->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
        $this->assertNull($c->fresh()->manager_employee_id);
    }

    public function test_self_and_foreign_manager_are_rejected(): void
    {
        $this->assign($this->employee, $this->employee->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
        $company = Company::create(['name' => 'Other']);
        $other = Employee::create(['company_id' => $company->id, 'employee_code' => 'OTHER', 'first_name' => 'Other', 'last_name' => 'Worker', 'display_name' => 'Other Worker', 'status' => 'active']);
        $this->assign($this->employee, $other->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
    }

    public function test_long_valid_hierarchy_has_no_arbitrary_depth_cap_and_cannot_close_cycle(): void
    {
        $chain = [$this->employee];
        for ($i = 0; $i < 70; $i++) {
            $chain[] = $this->worker('CHAIN'.$i);
        }
        for ($i = 0; $i < count($chain) - 1; $i++) {
            $chain[$i]->update(['manager_employee_id' => $chain[$i + 1]->id]);
        }
        $this->assign(end($chain), $chain[0]->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
        $this->assign($chain[0], null)->assertOk();
    }

    public function test_corrupt_ancestry_is_bounded_and_rejected_on_assignment(): void
    {
        $b = $this->worker('B');
        $c = $this->worker('C');
        // Simulate pre-existing corruption without going through the new domain service.
        DB::table('employees')->where('id', $b->id)->update(['manager_employee_id' => $c->id]);
        DB::table('employees')->where('id', $c->id)->update(['manager_employee_id' => $b->id]);
        $this->assign($this->employee, $b->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
        $before = DB::table('employees')->orderBy('id')->get()->toJson();
        $cycles = app(ReportingHierarchy::class)->cycles($this->company->id);
        $this->assertCount(1, $cycles);
        $this->assertEqualsCanonicalizing([$b->id, $c->id], $cycles[0]);
        $this->assertSame($before, DB::table('employees')->orderBy('id')->get()->toJson());
    }

    public function test_creation_and_scope_checks_use_the_same_manager_validation(): void
    {
        $b = $this->worker('B');
        $c = $this->worker('C');
        $this->postJson('/api/employees', $this->employeePayload(['employee_code' => 'VALID', 'manager_employee_id' => $b->id]))
            ->assertCreated()->assertJsonPath('data.employee.manager_employee_id', $b->id);
        DB::table('employees')->where('id', $b->id)->update(['manager_employee_id' => $c->id]);
        DB::table('employees')->where('id', $c->id)->update(['manager_employee_id' => $b->id]);
        $this->postJson('/api/employees', $this->employeePayload(['manager_employee_id' => $b->id]))->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
        $this->assertDatabaseMissing('employees', ['employee_code' => 'NEW']);
        $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']);
        $c->refresh()->update(['manager_employee_id' => null, 'branch_id' => $branch->id]);
        $this->signIn('company_admin', 'branch', ['branch_id' => $this->branch->id]);
        $this->assign($this->employee, $c->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');

        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Scoped', 'code' => 'SCOPED', 'status' => 'active']);
        $this->employee->refresh()->update(['department_id' => $department->id]);
        $this->signIn('company_admin', 'department', ['department_id' => $department->id]);
        $this->assign($this->employee, $c->id)->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
    }

    public function test_company_transfer_cannot_leave_existing_reports_in_another_company(): void
    {
        $report = $this->worker('REPORT');
        $report->update(['manager_employee_id' => $this->employee->id]);
        $other = Company::create(['name' => 'Other']);
        try {
            $this->employee->update(['company_id' => $other->id]);
            $this->fail('A company transfer left an invalid reporting link.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('manager_employee_id', $exception->errors());
        }
        $this->assertSame($this->company->id, $this->employee->fresh()->company_id);
    }

    private function worker(string $code): Employee
    {
        return Employee::create(['company_id' => $this->company->id, 'employee_code' => $code, 'first_name' => $code, 'last_name' => 'Worker', 'display_name' => $code.' Worker', 'status' => 'active']);
    }

    private function assign(Employee $employee, ?int $manager)
    {
        return $this->putJson('/api/employees/'.$employee->id, ['employee_code' => $employee->employee_code, 'first_name' => $employee->first_name,
            'last_name' => $employee->last_name, 'status' => 'active', 'manager_employee_id' => $manager, 'version' => $employee->fresh()->version]);
    }
}
