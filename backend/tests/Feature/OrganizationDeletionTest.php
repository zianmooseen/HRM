<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\MohreEstablishment;
use App\Models\Role;
use App\Models\TemporaryWorker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class OrganizationDeletionTest extends StoryTestCase
{
    #[DataProvider('structures')]
    public function test_referenced_structure_cannot_be_deleted_until_employee_is_reassigned(string $route, string $model, string $field, string $action): void
    {
        $structure = $model::create(['company_id' => $this->company->id, 'name' => 'Referenced', 'title' => 'Referenced', 'code' => 'REF', 'status' => 'active']);
        $this->employee->update([$field => $structure->id]);
        $this->deleteJson('/api/'.$route.'/'.$structure->id)->assertConflict()->assertJsonPath('success', false);
        $this->assertNull($structure->fresh()->deleted_at);
        $this->assertSame($structure->id, $this->employee->fresh()->getAttribute($field));
        $this->assertDatabaseMissing('audit_logs', ['action' => $action.'.deleted', 'auditable_id' => $structure->id]);
        $this->employee->refresh()->update([$field => null]);
        $this->deleteJson('/api/'.$route.'/'.$structure->id)->assertOk();
        $this->assertSoftDeleted($structure);
        $this->assertSame(1, AuditLog::where('action', $action.'.deleted')->where('auditable_id', $structure->id)->count());
    }

    public static function structures(): array
    {
        return [['branches', Branch::class, 'branch_id', 'branch'], ['departments', Department::class, 'department_id', 'department'],
            ['job-titles', JobTitle::class, 'job_title_id', 'job_title']];
    }

    public function test_archived_and_soft_deleted_employees_still_protect_historical_branch_reference(): void
    {
        $this->employee->update(['status' => 'archived']);
        $this->employee->delete();
        $this->deleteJson('/api/branches/'.$this->branch->id)->assertConflict();
        $this->assertNull($this->branch->fresh()->deleted_at);
    }

    public function test_branch_with_department_is_protected_even_without_employee(): void
    {
        $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Department branch', 'code' => 'DEPT', 'status' => 'active']);
        Department::create(['company_id' => $this->company->id, 'branch_id' => $branch->id, 'name' => 'Child', 'code' => 'CHILD', 'status' => 'active']);
        $this->deleteJson('/api/branches/'.$branch->id)->assertConflict();
    }

    public function test_assignment_to_deleted_structure_is_rejected_without_partial_employee(): void
    {
        $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Deleted', 'code' => 'DEL', 'status' => 'active']);
        $branch->delete();
        try {
            Employee::create([...$this->employeePayload(), 'display_name' => 'Automation Fixture', 'company_id' => $this->company->id, 'branch_id' => $branch->id]);
            $this->fail('Deleted branch accepted by model creation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('branch_id', $exception->errors());
        }
        $this->assertDatabaseMissing('employees', ['employee_code' => 'NEW']);
    }

    public function test_non_employee_dependencies_and_hidden_employee_references_are_preserved(): void
    {
        $shared = Department::create(['company_id' => $this->company->id, 'name' => 'Shared', 'code' => 'SHARED', 'status' => 'active']);
        $hidden = Branch::create(['company_id' => $this->company->id, 'name' => 'Hidden', 'code' => 'HIDDEN', 'status' => 'active']);
        $this->employee->update(['branch_id' => $hidden->id, 'department_id' => $shared->id]);
        $this->deleteJson('/api/departments/'.$shared->id.'?scope_company_id='.$this->company->id.'&scope_branch_id='.$this->branch->id)->assertConflict();

        foreach (['role', 'policy', 'mohre', 'temporary'] as $kind) {
            $branch = Branch::create(['company_id' => $this->company->id, 'name' => $kind, 'code' => strtoupper($kind), 'status' => 'active']);
            match ($kind) {
                'role' => $this->actor->roles()->attach(Role::where('slug', 'company_admin')->firstOrFail(), ['company_id' => $this->company->id, 'branch_id' => $branch->id, 'scope' => 'branch']),
                'policy' => DB::table('leave_policies')->insert(['company_id' => $this->company->id, 'legal_rule_set_id' => DB::table('legal_rule_sets')->value('id'), 'name' => 'Retained', 'applies_to_branch_id' => $branch->id, 'effective_from' => '2026-01-01']),
                'mohre' => MohreEstablishment::create(['company_id' => $this->company->id, 'branch_id' => $branch->id, 'establishment_name' => 'Retained', 'mohre_establishment_number' => 'RETAINED']),
                default => TemporaryWorker::create(['company_id' => $this->company->id, 'branch_id' => $branch->id, 'name' => 'Retained', 'wage_basis' => 'daily', 'rate' => 100, 'currency' => 'AED']),
            };
            $this->deleteJson('/api/branches/'.$branch->id)->assertConflict();
            $this->assertNull($branch->fresh()->deleted_at);
        }
    }

    public function test_zero_organization_id_is_a_validation_error_not_a_database_failure(): void
    {
        try {
            $this->employee->update(['branch_id' => 0]);
            $this->fail('A zero branch ID was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('branch_id', $exception->errors());
        }
        $this->assertSame($this->branch->id, $this->employee->fresh()->branch_id);
    }

    public function test_deletion_and_audit_are_atomic(): void
    {
        $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Rollback', 'code' => 'ROLL', 'status' => 'active']);
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, fn () => throw new \RuntimeException('Controlled audit failure'));
        try {
            $this->deleteJson('/api/branches/'.$branch->id)->assertStatus(500);
            $this->assertNull($branch->fresh()->deleted_at);
        } finally {
            Event::forget($event);
        }
        $this->deleteJson('/api/branches/'.$branch->id)->assertOk();
    }

    public function test_unauthorized_and_foreign_company_deletions_are_denied(): void
    {
        $company = Company::create(['name' => 'Other']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Foreign', 'code' => 'FOREIGN', 'status' => 'active']);
        $this->deleteJson('/api/branches/'.$branch->id)->assertForbidden();
        $this->signIn('employee', 'self');
        $this->deleteJson('/api/branches/'.$this->branch->id)->assertForbidden();
        $this->assertNull($branch->fresh()->deleted_at);
    }
}
