<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WpsPayrollBatch;
use Database\Seeders\LegalRuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeePaginationAndAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_index_supports_bounded_server_side_pagination_and_sql_scoping(): void
    {
        $this->seed([RoleAndPermissionSeeder::class, LegalRuleSeeder::class]);
        [$company, $admin] = $this->userWithRole('company_admin');
        $branchA = $company->branches()->create(['name' => 'Alpha', 'code' => 'ALP']);
        $branchB = $company->branches()->create(['name' => 'Beta', 'code' => 'BET']);
        for ($i = 1; $i <= 5; $i++) {
            Employee::create([
                'company_id' => $company->id,
                'branch_id' => $i <= 3 ? $branchA->id : $branchB->id,
                'employee_code' => sprintf('PAG-%03d', $i),
                'first_name' => 'Worker',
                'last_name' => (string) $i,
                'display_name' => sprintf('Worker %03d', $i),
                'status' => 'active',
            ]);
        }

        Sanctum::actingAs($admin);
        $this->getJson('/api/employees?page=1&per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.employees')
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.per_page', 2)
            ->assertJsonPath('data.meta.total', 5)
            ->assertJsonPath('data.meta.last_page', 3);

        // Literal SQL LIKE wildcards must not broaden results.
        $this->getJson('/api/employees?search=%25&page=1&per_page=10')
            ->assertOk()
            ->assertJsonCount(0, 'data.employees')
            ->assertJsonPath('data.meta.total', 0);

        // Branch-scoped manager only sees branchA employees.
        $manager = User::factory()->create();
        $role = Role::query()->where('slug', 'department_manager')->firstOrFail();
        $manager->roles()->attach($role->id, ['company_id' => $company->id, 'branch_id' => $branchA->id, 'scope' => 'branch']);
        Sanctum::actingAs($manager);
        $this->getJson('/api/employees?page=1&per_page=10')
            ->assertOk()
            ->assertJsonCount(3, 'data.employees')
            ->assertJsonPath('data.meta.total', 3);
    }

    public function test_audit_snapshots_fail_closed_for_unclassified_and_financial_events(): void
    {
        $this->seed([RoleAndPermissionSeeder::class, LegalRuleSeeder::class]);
        [$company, $hr] = $this->userWithRole('hr_manager');

        $unknown = AuditLog::create([
            'company_id' => $company->id, 'actor_user_id' => $hr->id,
            'action' => 'mystery_module.updated', 'auditable_type' => Company::class, 'auditable_id' => $company->id,
            'before_json' => ['secret' => 'old'], 'after_json' => ['secret' => 'new'],
        ]);
        $termination = AuditLog::create([
            'company_id' => $company->id, 'actor_user_id' => $hr->id,
            'action' => 'employee_termination.created', 'auditable_type' => Company::class, 'auditable_id' => $company->id,
            'before_json' => null, 'after_json' => ['final_settlement_amount' => '25000.00'],
        ]);
        $wps = AuditLog::create([
            'company_id' => $company->id, 'actor_user_id' => $hr->id,
            'action' => 'wps_payroll_batch.status_updated', 'auditable_type' => WpsPayrollBatch::class, 'auditable_id' => 1,
            'before_json' => ['status' => 'generated'], 'after_json' => ['status' => 'paid'],
        ]);
        $nonEmployeeSalary = AuditLog::create([
            'company_id' => $company->id, 'actor_user_id' => $hr->id,
            'action' => 'employee_onboarding.completed', 'auditable_type' => Company::class, 'auditable_id' => $company->id,
            'before_json' => null, 'after_json' => ['status' => 'completed', 'basic_salary' => '15000.00', 'bank_iban' => 'AE070331234567890123456'],
        ]);

        Sanctum::actingAs($hr);
        foreach ([$unknown, $termination, $wps] as $log) {
            $this->getJson('/api/audit-logs/'.$log->id)
                ->assertOk()
                ->assertJsonPath('data.audit_log.snapshots_visible', false)
                ->assertJsonPath('data.audit_log.before', null)
                ->assertJsonPath('data.audit_log.after', null);
        }

        $this->getJson('/api/audit-logs/'.$nonEmployeeSalary->id)
            ->assertOk()
            ->assertJsonPath('data.audit_log.snapshots_visible', true)
            ->assertJsonPath('data.audit_log.after.status', 'completed')
            ->assertJsonMissingPath('data.audit_log.after.basic_salary')
            ->assertJsonMissingPath('data.audit_log.after.bank_iban');
    }

    public function test_lookup_is_bounded_and_excludes_descendants_at_each_directory_size(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        [$company, $admin] = $this->userWithRole('company_admin');
        Sanctum::actingAs($admin);

        $inserted = 0;
        $measurements = [];
        foreach ([100, 1000, 5000, 10000] as $size) {
            foreach (array_chunk(range($inserted + 1, $size), 100) as $batch) {
                Employee::query()->insert(array_map(fn ($index) => [
                    'company_id' => $company->id, 'employee_code' => 'LOAD-'.$index,
                    'first_name' => 'Synthetic', 'last_name' => 'Worker', 'display_name' => sprintf('Synthetic %05d', $index),
                    'status' => 'active',
                ], $batch));
            }
            $inserted = $size;
            $subject = Employee::where('employee_code', 'LOAD-1')->firstOrFail();
            $child = Employee::where('employee_code', 'LOAD-2')->firstOrFail();
            $child->update(['manager_employee_id' => $subject->id]);

            $connection = DB::connection();
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $start = hrtime(true);
            $directory = $this->getJson('/api/employees?per_page=25')->assertOk()
                ->assertJsonCount(25, 'data.employees')->assertJsonPath('data.meta.total', $size);
            $directoryMeasurement = ['ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'bytes' => strlen($directory->getContent()), 'queries' => count($connection->getQueryLog())];
            $this->assertLessThan(64000, $directoryMeasurement['bytes']);
            $this->assertLessThan(30, $directoryMeasurement['queries']);
            $connection->flushQueryLog();
            $start = hrtime(true);
            $response = $this->getJson('/api/employees/lookup?manager_for='.$subject->id)->assertOk()
                ->assertJsonCount(40, 'data.employees');
            $lookupMeasurement = ['ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'bytes' => strlen($response->getContent()), 'queries' => count($connection->getQueryLog())];
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            $this->assertLessThan(30, $lookupMeasurement['queries']);
            $lookup = $response->json('data.employees');
            $this->assertNotContains($subject->id, array_column($lookup, 'id'));
            $this->assertNotContains($child->id, array_column($lookup, 'id'));
            $this->assertSame(['id', 'display_name', 'employee_code'], array_keys($lookup[0]));
            $measurements[] = ['employees' => $size, 'directory' => $directoryMeasurement, 'lookup' => $lookupMeasurement];
        }

        if ($path = getenv('HRM_QA_DIRECTORY_METRICS')) {
            file_put_contents($path, json_encode(['database' => DB::connection()->getDriverName(), 'samples' => $measurements], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
    }

    public function test_department_audit_grant_keeps_directory_metadata_and_scopes_historical_financial_data(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        [$company, $admin] = $this->userWithRole('company_admin');
        $inside = $company->departments()->create(['name' => 'Included', 'code' => 'IN']);
        $outside = $company->departments()->create(['name' => 'Excluded', 'code' => 'OUT']);
        $scoped = User::factory()->create();
        $role = Role::create(['company_id' => $company->id, 'slug' => 'audit-department', 'name' => 'Department audit']);
        $role->permissions()->sync(Permission::whereIn('slug', ['audit_logs.view', 'employees.view_salary'])->pluck('id'));
        $scoped->roles()->attach($role, ['company_id' => $company->id, 'scope' => 'department', 'department_id' => $inside->id]);
        Sanctum::actingAs($scoped);

        foreach ([$inside, $outside] as $department) {
            $employee = $company->employees()->create(['department_id' => $department->id, 'employee_code' => $department->code,
                'first_name' => 'Synthetic', 'last_name' => 'Employee', 'display_name' => 'Synthetic Employee', 'status' => 'active']);
            $log = AuditLog::create(['company_id' => $company->id, 'actor_user_id' => $admin->id, 'action' => 'employee.updated',
                'auditable_type' => Employee::class, 'auditable_id' => $employee->id,
                'before_json' => ['status' => 'draft'], 'after_json' => ['status' => 'active', 'basic_salary' => '9000.00',
                    'government' => ['passport_number' => 'SYNTHETIC-ID'], 'password_hash' => 'SYNTHETIC-SECRET']]);
            $response = $this->getJson('/api/audit-logs/'.$log->id)->assertOk()->assertJsonPath('data.audit_log.action', 'employee.updated')
                ->assertJsonPath('data.audit_log.snapshots_visible', $department->is($inside));
            if ($department->is($inside)) {
                $response->assertJsonPath('data.audit_log.after.basic_salary', '9000.00')
                    ->assertJsonMissingPath('data.audit_log.after.government.passport_number')
                    ->assertJsonMissingPath('data.audit_log.after.password_hash');
            } else {
                $response->assertJsonPath('data.audit_log.after', null);
            }
        }
    }

    private function userWithRole(string $roleSlug): array
    {
        $company = Company::query()->create(['name' => 'Test Company']);
        $user = User::factory()->create();
        $role = Role::query()->where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id, ['company_id' => $company->id, 'scope' => 'company']);

        return [$company, $user];
    }
}
