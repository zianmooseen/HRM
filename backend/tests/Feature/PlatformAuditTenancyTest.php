<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PlatformClient;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class PlatformAuditTenancyTest extends TestCase
{
    protected bool $legacySchema = false;

    public function test_platform_and_clients_resolve_colliding_audit_ids_only_in_their_own_database(): void
    {
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Requires guarded QA PostgreSQL.');
        }
        $database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $manager = app(TenantDatabaseManager::class);
            $admin = User::where('username', 'ten001.operator')->firstOrFail();
            AuditLog::forceCreate(['id' => 900000, 'actor_user_id' => $admin->id, 'action' => 'subscription_plan.created',
                'auditable_type' => SubscriptionPlan::class, 'auditable_id' => 1, 'after_json' => ['name' => 'CENTRAL-ONLY']]);
            foreach (['A', 'B'] as $alias) {
                $info = $fixture['companies'][$alias];
                $manager->run(PlatformClient::findOrFail($info['client_id']), function () use ($info, $alias): void {
                    $actor = User::where('username', $info['login'])->firstOrFail();
                    AuditLog::forceCreate(['id' => 900000, 'company_id' => $info['company_id'], 'actor_user_id' => $actor->id,
                        'action' => 'employee.updated', 'auditable_type' => Employee::class, 'auditable_id' => 7001,
                        'after_json' => ['private_marker' => 'PRIVATE-'.$alias]]);
                    Sanctum::actingAs($actor);
                    $this->getJson('/api/platform/audit-logs')->assertForbidden();
                    $this->getJson('/api/platform/audit-logs/900000')->assertForbidden();
                    $this->getJson('/api/audit-logs/900000')->assertOk()->assertJsonPath('data.audit_log.after.private_marker', 'PRIVATE-'.$alias);
                    // A tenant-local super-admin slug must never become platform authorization.
                    $actor->roles()->attach(Role::where('slug', 'super_admin')->firstOrFail(), ['scope' => 'global']);
                    Sanctum::actingAs($actor->fresh());
                    $this->getJson('/api/platform/audit-logs')->assertForbidden();
                });
            }
            Sanctum::actingAs($admin);
            $connections = [];
            DB::listen(function (QueryExecuted $event) use (&$connections): void {
                if (str_contains($event->sql, '"audit_logs"')) {
                    $connections[] = $event->connection->getDatabaseName();
                }
            });
            $rows = $this->getJson('/api/platform/audit-logs')->assertOk()->json('data.audit_logs');
            $this->assertContains(900000, array_column($rows, 'id'));
            $this->assertNotContains('Employee', array_column($rows, 'auditable_type'));
            $this->getJson('/api/platform/audit-logs/900000')->assertOk()->assertJsonPath('data.audit_log.after.name', 'CENTRAL-ONLY')
                ->assertJsonPath('data.audit_log.company_id', null)->assertJsonPath('data.audit_log.reference_labels', [])
                ->assertJsonPath('data.audit_log.employees', []);
            $this->assertSame([$database], array_values(array_unique($connections)));
            $this->assertNull($manager->current());
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('ten001_central');
            PostgresTenancyFixture::cleanup($database);
        }
    }
}
