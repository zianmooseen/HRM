<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PlatformClient;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use RuntimeException;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class PostgresClientTenancyTest extends TestCase
{
    protected bool $legacySchema = false;

    private string $database;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Run with phpunit.postgres.xml against the disposable QA PostgreSQL server.');
        }
        $this->database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        $this->fixture = PostgresTenancyFixture::create($this->database);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->database)) {
                DB::setDefaultConnection('pgsql');
                DB::purge('ten001_central');
                PostgresTenancyFixture::cleanup($this->database);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function restored(): void
    {
        $this->assertSame('ten001_central', DB::getDefaultConnection());
        $this->assertNull(app(TenantDatabaseManager::class)->current());
        $this->assertSame($this->database, DB::selectOne('SELECT current_database() AS name')->name);
        $this->assertFalse(Schema::hasTable('employees'));
    }

    private function inside(PlatformClient $client, string $alias): Employee
    {
        $manager = app(TenantDatabaseManager::class);
        $connection = DB::connection();
        $this->assertSame($client->id, $manager->current()?->id);
        $this->assertSame($manager->connectionName($client), DB::getDefaultConnection());
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame('pgsql', $connection->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->assertSame($client->database_name, $connection->selectOne('SELECT current_database() AS name')->name);
        $employee = Employee::findOrFail(PostgresTenancyFixture::EMPLOYEE_ID);
        $this->assertSame($client->company_id, $employee->company_id);
        $this->assertSame('TEN001 Employee '.$alias, $employee->display_name);

        return $employee;
    }

    public function test_real_postgres_a_b_a_operations_restore_the_central_connection_each_time(): void
    {
        $manager = app(TenantDatabaseManager::class);
        for ($iteration = 1; $iteration <= 10; $iteration++) {
            foreach (['A', 'B', 'A'] as $alias) {
                $client = PlatformClient::findOrFail($this->fixture['companies'][$alias]['client_id']);
                $manager->run($client, function () use ($client, $alias, $iteration) {
                    $employee = $this->inside($client, $alias);
                    $employee->update(['phone' => 'TEN001-PHONE-'.$alias.'-aba-'.$iteration]);
                    $this->assertSame('TEN001-PHONE-'.$alias.'-aba-'.$iteration, $employee->fresh()->phone);
                });
                $this->restored();
            }
        }
        $oracle = PostgresTenancyFixture::inspect($this->fixture);
        foreach (['A', 'B'] as $alias) {
            $this->assertSame('TEN001-PHONE-'.$alias.'-aba-10', $oracle['tenants'][$alias]['employee']['phone']);
            $this->assertSame(0, $oracle['tenants'][$alias]['foreign_markers']);
        }
        $this->assertEmpty($oracle['central']['marker_matches']);
    }

    public function test_exception_in_postgres_a_is_cleaned_up_before_postgres_b_reads_and_writes(): void
    {
        $manager = app(TenantDatabaseManager::class);
        $a = PlatformClient::findOrFail($this->fixture['companies']['A']['client_id']);
        $b = PlatformClient::findOrFail($this->fixture['companies']['B']['client_id']);
        for ($iteration = 1; $iteration <= 10; $iteration++) {
            try {
                $manager->run($a, function () use ($a, $iteration) {
                    $this->inside($a, 'A')->update(['phone' => 'TEN001-PHONE-A-exception-'.$iteration]);
                    throw new RuntimeException('TEN001 controlled exception');
                });
                $this->fail('The controlled exception must propagate.');
            } catch (RuntimeException $exception) {
                $this->assertSame('TEN001 controlled exception', $exception->getMessage());
            }
            $this->restored();
            $manager->run($b, function () use ($b, $iteration) {
                $employee = $this->inside($b, 'B');
                $expected = $iteration === 1 ? 'TEN001-PHONE-B-initial' : 'TEN001-PHONE-B-recovery-'.($iteration - 1);
                $this->assertSame($expected, $employee->phone);
                $employee->update(['phone' => 'TEN001-PHONE-B-recovery-'.$iteration]);
            });
            $this->restored();
        }
        $oracle = PostgresTenancyFixture::inspect($this->fixture);
        $this->assertSame('TEN001-PHONE-A-exception-10', $oracle['tenants']['A']['employee']['phone']);
        $this->assertSame('TEN001-PHONE-B-recovery-10', $oracle['tenants']['B']['employee']['phone']);
        $this->assertSame(0, $oracle['tenants']['B']['foreign_markers']);
        $this->assertEmpty($oracle['central']['marker_matches']);
    }

    public function test_postgres_identity_mismatch_never_invokes_callback_and_restores_central_before_b(): void
    {
        $manager = app(TenantDatabaseManager::class);
        $a = PlatformClient::findOrFail($this->fixture['companies']['A']['client_id']);
        $b = PlatformClient::findOrFail($this->fixture['companies']['B']['client_id']);
        $manager->run($a, function () use ($a) {
            $this->inside($a, 'A');
            DB::table('tenant_identity')->update(['uuid' => $this->fixture['companies']['B']['uuid']]);
        });
        $this->restored();
        $invoked = false;
        try {
            $manager->run($a, function () use (&$invoked) {
                $invoked = true;
            });
            $this->fail('Identity mismatch must fail closed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('identity', $exception->getMessage());
        }
        $this->assertFalse($invoked);
        $this->restored();
        $manager->run($b, function () use ($b) {
            $this->inside($b, 'B')->update(['phone' => 'TEN001-PHONE-B-after-mismatch']);
        });
        $this->restored();
        $oracle = PostgresTenancyFixture::inspect($this->fixture);
        $this->assertSame('TEN001-PHONE-A-initial', $oracle['tenants']['A']['employee']['phone']);
        $this->assertSame('TEN001-PHONE-B-after-mismatch', $oracle['tenants']['B']['employee']['phone']);
        $this->assertEmpty($oracle['central']['marker_matches']);
    }

    public function test_postgres_upgrade_migrates_existing_employee_and_preserves_paused_tenant(): void
    {
        $manager = app(TenantDatabaseManager::class);
        $a = PlatformClient::findOrFail($this->fixture['companies']['A']['client_id']);
        $b = PlatformClient::findOrFail($this->fixture['companies']['B']['client_id']);
        $migration = '2026_12_13_000001_add_employee_version';

        // Recreate the pre-version schema only inside this test's disposable tenant A.
        $manager->run($a, function () use ($migration) {
            (require database_path('migrations/client/'.$migration.'.php'))->down();
            $this->assertSame(1, DB::table('migrations')->where('migration', $migration)->delete());
            $this->assertFalse(Schema::hasColumn('employees', 'version'));
        });
        $manager->run($b, fn () => Employee::findOrFail(PostgresTenancyFixture::EMPLOYEE_ID)->update(['phone' => 'TEN001-PHONE-B-preserved']));
        $this->artisan('clients:maintenance', ['client' => $b->client_code])->assertSuccessful();
        $pausedVersion = $b->refresh()->session_version;
        $initialVersion = $a->session_version;

        // Simulate the deployment's application maintenance flag without touching shared runtime state.
        $this->mock(MaintenanceMode::class, fn ($mode) => $mode->shouldReceive('active')->andReturn(true));
        $this->artisan('clients:upgrade', ['--force' => true])->assertSuccessful();

        $this->assertNull($a->refresh()->maintenance_at);
        $this->assertSame($initialVersion + 1, $a->session_version);
        $this->assertNotNull($b->refresh()->maintenance_at);
        $this->assertSame($pausedVersion, $b->session_version);
        $manager->run($a, function () use ($a, $migration) {
            $employee = $this->inside($a, 'A');
            $this->assertSame('TEN001-PHONE-A-initial', $employee->phone);
            $this->assertSame(1, $employee->version);
            $this->assertSame(1, DB::table('migrations')->where('migration', $migration)->count());
            $employee->update(['phone' => 'TEN001-PHONE-A-upgraded']);
            $this->assertSame(2, $employee->fresh()->version);
        });
        $manager->run($b, function () use ($b) {
            $employee = $this->inside($b, 'B');
            $this->assertSame('TEN001-PHONE-B-preserved', $employee->phone);
            $this->assertSame(2, $employee->version);
        }, provisioning: true);
        $this->restored();
    }
}
