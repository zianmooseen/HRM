<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class OrganizationStoryTest extends StoryTestCase
{
    #[DataProvider('structures')]
    public function test_unused_organization_structure_crud_duplicate_codes_and_audit(string $route, string $key, string $label, string $action): void
    {
        $payload = [$label => 'قِسم Synthetic', 'code' => 'QA', 'status' => 'active'];
        $id = $this->postJson('/api/'.$route, $payload)->assertCreated()->json('data.'.$key.'.id');
        $this->postJson('/api/'.$route, $payload)->assertUnprocessable();
        $payload[$label] = 'Renamed synthetic';
        $this->putJson("/api/{$route}/{$id}", $payload)->assertOk()->assertJsonPath('data.'.$key.'.'.$label, $payload[$label]);
        $this->getJson('/api/'.$route)->assertOk();
        $this->deleteJson("/api/{$route}/{$id}")->assertOk();
        $this->assertSoftDeleted(str_replace('-', '_', $route), ['id' => $id]);
        foreach (['created', 'updated', 'deleted'] as $verb) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action.'.'.$verb, 'company_id' => $this->company->id]);
        }
    }

    public static function structures(): array
    {
        return ['ORG-004 branch lifecycle' => ['branches', 'branch', 'name', 'branch'],
            'ORG-007 department lifecycle' => ['departments', 'department', 'name', 'department'],
            'ORG-008 job title lifecycle' => ['job-titles', 'job_title', 'title', 'job_title']];
    }

    public function test_company_update_is_tenant_owned_and_audited(): void
    {
        $other = Company::create(['name' => 'Untouched']);
        $this->putJson('/api/company', ['name' => 'Updated fixture', 'legal_name' => 'Updated LLC', 'timezone' => 'Asia/Dubai', 'default_currency' => 'AED', 'country' => 'AE', 'status' => 'active', 'emiratisation_category' => 'not_applicable'])
            ->assertOk()->assertJsonPath('data.company.name', 'Updated fixture');
        $this->assertSame('Untouched', $other->fresh()->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'company.updated', 'company_id' => $this->company->id]);
    }

    public function test_employee_duplicate_codes_and_unicode_search_preserve_records(): void
    {
        $payload = $this->employeePayload(['first_name' => 'عائشة', 'last_name' => "O'Neil", 'basic_salary' => 2500]);
        $id = $this->postJson('/api/employees', $payload)->assertCreated()->json('data.employee.id');
        $this->postJson('/api/employees', $payload)->assertUnprocessable();
        $this->getJson('/api/employees?search='.urlencode('عائشة'))->assertOk()->assertJsonCount(1, 'data.employees')->assertJsonPath('data.employees.0.id', $id);
        $this->putJson('/api/employees/'.$id, [...$payload, 'version' => Employee::findOrFail($id)->version, 'phone' => '+971500000000'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee.updated', 'auditable_id' => $id]);
        $this->deleteJson('/api/employees/'.$id)->assertOk();
        $this->getJson('/api/employees/'.$id)->assertNotFound();
        $this->assertSoftDeleted('employees', ['id' => $id]);
    }

    public function test_draft_creation_ignores_forged_actor_and_company_fields(): void
    {
        $other = Company::create(['name' => 'Foreign']);
        $id = $this->postJson('/api/employees', $this->employeePayload(['company_id' => $other->id, 'created_by' => 999999]))
            ->assertCreated()->json('data.employee.id');
        $this->assertDatabaseHas('employees', ['id' => $id, 'company_id' => $this->company->id, 'created_by' => $this->actor->id, 'user_id' => null, 'status' => 'draft']);
    }

    public function test_salary_is_redacted_after_permission_is_removed(): void
    {
        $this->signIn('hr_manager');
        $row = $this->getJson('/api/employees/'.$this->employee->id)->assertOk()->json('data.employee');
        foreach (['basic_salary', 'monthly_salary', 'bank_iban', 'bank_routing_code'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }
    }
}
