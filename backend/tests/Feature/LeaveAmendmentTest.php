<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveAmendmentTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private User $admin;

    private Employee $employee;

    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-28T05:00:00Z'));
        $this->seed([RoleAndPermissionSeeder::class, LeaveTypeSeeder::class]);
        $this->company = Company::create(['name' => 'Leave amendment test', 'timezone' => 'Asia/Dubai']);
        $this->owner = $this->user('employee', 'self');
        $this->admin = $this->user('company_admin', 'company');
        $this->employee = Employee::create(['company_id' => $this->company->id, 'user_id' => $this->owner->id,
            'employee_code' => 'AMEND-1', 'first_name' => 'Test', 'last_name' => 'Employee', 'display_name' => 'Test Employee', 'status' => 'active']);
        $this->type = LeaveType::where('code', 'annual_leave')->firstOrFail();
        EmployeeLeaveBalance::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => $this->type->id, 'leave_year' => 2027, 'accrued_days' => 20, 'closing_balance' => 20]);
    }

    public function test_owner_can_edit_and_cancel_pending_leave_with_exact_reservation(): void
    {
        Sanctum::actingAs($this->owner);
        $path = $this->createRequest();
        $this->assertBalance('1.00', '0.00');
        $this->putJson($path, $this->payload('2027-01-05', '2027-01-07'))
            ->assertOk()->assertJsonPath('data.leave_request.working_days', '3.00');
        $this->assertBalance('3.00', '0.00');
        $this->postJson($path.'/cancel')->assertOk()->assertJsonPath('data.leave_request.status', 'cancelled');
        $this->postJson($path.'/cancel')->assertConflict();
        $this->assertBalance('0.00', '0.00');
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave_request.amended']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave_request.cancelled']);
    }

    public function test_admin_can_amend_upcoming_approval_but_cannot_change_generated_payroll(): void
    {
        Sanctum::actingAs($this->owner);
        $path = $this->createRequest();
        Sanctum::actingAs($this->admin);
        $this->postJson($path.'/approve')->assertOk();

        Sanctum::actingAs($this->owner);
        $this->putJson($path, $this->payload('2027-01-05', '2027-01-06'))->assertForbidden();
        $this->postJson($path.'/cancel')->assertConflict();

        Sanctum::actingAs($this->admin);
        $this->putJson($path, $this->payload('2027-01-05', '2027-01-06'))
            ->assertOk()->assertJsonPath('data.leave_request.status', 'approved');
        $this->assertBalance('0.00', '2.00');
        PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2027-01-01',
            'period_end' => '2027-01-31', 'status' => 'processed']);
        $this->putJson($path, $this->payload('2027-01-06', '2027-01-08'))->assertConflict();
        $this->assertBalance('0.00', '2.00');
        $this->getJson($path)->assertOk()->assertJsonPath('data.leave_request.start_date', '2027-01-05');
    }

    private function user(string $role, string $scope): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', $role)->firstOrFail()->id, [
            'company_id' => $this->company->id, 'scope' => $scope,
        ]);

        return $user;
    }

    private function createRequest(): string
    {
        $request = $this->postJson('/api/leave-requests', [
            ...$this->payload('2027-01-04', '2027-01-04'),
            'employee_id' => $this->employee->id,
        ])->assertCreated();

        return '/api/leave-requests/'.$request->json('data.leave_request.id');
    }

    private function payload(string $start, string $end): array
    {
        return ['leave_type_id' => $this->type->id, 'start_date' => $start, 'end_date' => $end];
    }

    private function assertBalance(string $pending, string $used): void
    {
        $balance = EmployeeLeaveBalance::where('employee_id', $this->employee->id)->firstOrFail();
        $this->assertSame($pending, $balance->pending_days);
        $this->assertSame($used, $balance->used_days);
    }
}
