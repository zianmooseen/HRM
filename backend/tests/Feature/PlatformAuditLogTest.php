<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformAuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected bool $legacySchema = false;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->admin = $this->signIn('super_admin');
    }

    public function test_platform_history_includes_global_plan_without_selecting_a_company(): void
    {
        // The old company endpoint cannot read a global plan event in a platform-only schema.
        $this->getJson('/api/audit-logs')->assertUnprocessable();
        $id = $this->createPlan();
        $log = AuditLog::where('auditable_type', SubscriptionPlan::class)->where('auditable_id', $id)->sole();
        $this->assertSame($this->admin->id, $log->actor_user_id);
        $this->assertNull($log->company_id);
        $this->getJson('/api/platform/audit-logs')->assertOk()->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.audit_logs.0.id', $log->id)->assertJsonPath('data.audit_logs.0.action', 'subscription_plan.created')
            ->assertJsonPath('data.audit_logs.0.actor_user_id', $this->admin->id)->assertJsonPath('data.audit_logs.0.before', null)
            ->assertJsonPath('data.audit_logs.0.after', null)->assertJsonPath('data.audit_logs.0.snapshots_visible', false);
        $this->getJson('/api/platform/audit-logs/'.$log->id)->assertOk()->assertJsonPath('data.audit_log.after.code', 'AUDIT-TEST')
            ->assertJsonPath('data.audit_log.snapshots_visible', true)->assertJsonPath('data.audit_log.employees', []);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_history_does_not_inherit_a_saved_company_selection_and_supports_explicit_filters(): void
    {
        $this->createPlan();
        $company = Company::create(['name' => 'Billing company']);
        $log = AuditLog::forceCreate(['company_id' => $company->id, 'actor_user_id' => $this->admin->id, 'action' => 'billing_invoice.created',
            'auditable_type' => BillingInvoice::class, 'auditable_id' => 42, 'created_at' => '2026-12-20 12:00:00']);
        $this->getJson('/api/platform/audit-logs?scope_company_id='.$company->id.'&scope_branch_id=999')
            ->assertOk()->assertJsonPath('data.meta.total', 2);
        $this->getJson('/api/platform/audit-logs?company_id='.$company->id.'&module=billing_invoice&action=created&actor_user_id='.$this->admin->id.'&date_from=2026-12-20&date_to=2026-12-20')
            ->assertOk()->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.audit_logs.0.id', $log->id);
        $this->getJson('/api/platform/audit-logs?per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data.audit_logs')->assertJsonPath('data.meta.last_page', 2);
        $this->getJson('/api/platform/audit-logs?date_to=2099-01-01')->assertOk();
        $this->getJson('/api/platform/audit-logs?module=no_matches')->assertOk()->assertJsonCount(0, 'data.audit_logs');
        $this->getJson('/api/platform/audit-logs/999999')->assertNotFound();
        $this->getJson('/api/platform/audit-logs/not-a-number')->assertNotFound();
        $this->getJson('/api/platform/audit-logs/999999999999999999999999999')->assertNotFound();
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_return_validation_errors(string $query, string $field): void
    {
        $this->getJson('/api/platform/audit-logs?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidFilters(): array
    {
        return [['per_page=101', 'per_page'], ['per_page=0', 'per_page'], ['page=0', 'page'], ['actor_user_id[]=1', 'actor_user_id'],
            ['company_id=invalid', 'company_id'], ['date_from=bad', 'date_from'], ['date_from=2026-12-20&date_to=2026-12-19', 'date_to'],
            ['module[]=client', 'module'], ['action[]=created', 'action'], ['date_to=bad', 'date_to'], ['employee_id=1', 'employee_id']];
    }

    public function test_customers_and_unauthenticated_users_cannot_read_platform_history(): void
    {
        foreach (['company_admin', 'hr_manager', 'payroll_manager', 'employee'] as $role) {
            $this->signIn($role);
            $this->getJson('/api/platform/audit-logs')->assertForbidden();
            $this->getJson('/api/platform/audit-logs/1?scope_company_id=1')->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/platform/audit-logs')->assertUnauthorized();
    }

    public function test_existing_audit_permission_is_required_for_platform_users(): void
    {
        Role::where('slug', 'super_admin')->firstOrFail()->permissions()->detach();
        $this->getJson('/api/platform/audit-logs')->assertForbidden();
        $this->getJson('/api/platform/audit-logs/1')->assertForbidden();
    }

    public function test_failed_plan_audit_rolls_back_creation_and_retry_logs_once(): void
    {
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, fn () => throw new \RuntimeException('Controlled audit failure'));
        try {
            $this->postJson('/api/platform/billing/plans', $this->planPayload())->assertStatus(500);
            $this->assertDatabaseCount('subscription_plans', 0);
            $this->assertDatabaseCount('audit_logs', 0);
        } finally {
            Event::forget($event);
        }
        $this->createPlan();
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_existing_snapshot_permission_redaction_also_applies_to_platform_history(): void
    {
        Role::where('slug', 'super_admin')->firstOrFail()->permissions()->sync(Permission::where('slug', 'audit_logs.view')->pluck('id'));
        $log = AuditLog::create(['actor_user_id' => $this->admin->id, 'action' => 'payroll_period.ran',
            'auditable_type' => 'PayrollPeriod', 'auditable_id' => 1, 'after_json' => ['amount' => 10000]]);
        $this->getJson('/api/platform/audit-logs/'.$log->id)->assertOk()->assertJsonPath('data.audit_log.snapshots_visible', false)
            ->assertJsonPath('data.audit_log.after', null)->assertJsonPath('data.audit_log.employees', []);
    }

    private function signIn(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', $role)->firstOrFail(), ['scope' => $role === 'super_admin' ? 'global' : 'company']);
        Sanctum::actingAs($user);

        return $user;
    }

    private function createPlan(): int
    {
        return $this->postJson('/api/platform/billing/plans', $this->planPayload())->assertCreated()->json('data.subscription_plan.id');
    }

    private function planPayload(): array
    {
        return ['name' => 'Audited plan', 'code' => 'AUDIT-TEST', 'billing_cycle' => 'monthly', 'price' => '10.00', 'currency' => 'AED', 'status' => 'active'];
    }
}
