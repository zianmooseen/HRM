<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\LegalRuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

abstract class StoryTestCase extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Branch $branch;

    protected Employee $employee;

    protected User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 14)->setTime(12, 0));
        $this->seed([RoleAndPermissionSeeder::class, LegalRuleSeeder::class, LeaveTypeSeeder::class]);
        $this->company = Company::create(['name' => 'Story fixtures', 'timezone' => 'Asia/Dubai', 'default_currency' => 'AED']);
        $this->branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Dubai', 'code' => 'DXB', 'status' => 'active']);
        $this->employee = Employee::create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'employee_code' => 'FIXTURE', 'first_name' => 'Synthetic', 'last_name' => 'Worker', 'display_name' => 'Synthetic Worker',
            'status' => 'active', 'hire_date' => '2024-01-01', 'basic_salary' => 9000]);
        $this->signIn('company_admin');
    }

    protected function signIn(string $slug, string $scope = 'company', array $extra = []): User
    {
        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('slug', $slug)->firstOrFail(), [
            'company_id' => $scope === 'global' ? null : $this->company->id, 'scope' => $scope, ...$extra,
        ]);
        Sanctum::actingAs($this->actor);

        return $this->actor;
    }

    protected function employeePayload(array $extra = []): array
    {
        return ['employee_code' => 'NEW', 'first_name' => 'Automation', 'last_name' => 'Fixture', 'status' => 'draft', ...$extra];
    }

    protected function leavePayload(array $extra = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => LeaveType::where('code', 'annual_leave')->value('id'),
            'start_date' => '2026-11-20', 'end_date' => '2026-11-21', 'reason' => 'Synthetic story', ...$extra];
    }
}
