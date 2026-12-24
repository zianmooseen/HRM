<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Employees\ReportingHierarchy;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class ReportingHierarchyConcurrencyTest extends TestCase
{
    protected bool $legacySchema = false;

    public function test_concurrent_mutually_cyclic_assignments_allow_only_one_edge(): void
    {
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Requires guarded QA PostgreSQL.');
        }
        $database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        $folder = '/private/tmp/hrm-leave-race-'.bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        $workers = [];
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $a = $fixture['companies']['A'];
            $ids = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($a['client_id']), function () use ($a) {
                $employee = Employee::findOrFail(7001);
                $employee->update(['status' => 'active', 'hire_date' => '2024-01-01', 'basic_salary' => '9000.00']);
                $other = Employee::create(['company_id' => $a['company_id'], 'employee_code' => 'MANAGER-B', 'first_name' => 'Manager', 'last_name' => 'B', 'display_name' => 'Manager B', 'status' => 'active']);
                $actor = User::where('username', $a['login'])->firstOrFail();

                return ['mode' => 'employee', 'client_id' => $a['client_id'], 'actor_id' => $actor->id,
                    'employee_ids' => [$employee->id, $other->id], 'employee_payloads' => [
                        ['employee_code' => $employee->employee_code, 'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'status' => 'active', 'version' => $employee->version, 'manager_employee_id' => $other->id],
                        ['employee_code' => $other->employee_code, 'first_name' => $other->first_name, 'last_name' => $other->last_name, 'status' => 'active', 'version' => $other->version, 'manager_employee_id' => $employee->id],
                    ]];
            });
            file_put_contents($folder.'/fixture.json', json_encode($ids, JSON_THROW_ON_ERROR));
            chmod($folder.'/fixture.json', 0600);
            $environment = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                'HRM_POSTGRES_TEST' => '1', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55433',
                'DB_DATABASE' => $database, 'DB_USERNAME' => 'hrm_qa', 'DB_PASSWORD' => 'hrm_qa_local_only', 'DATABASE_URL' => '',
                'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
                'APP_CONFIG_CACHE' => $folder.'/config.php', 'TENANT_TEMPLATE_CONNECTION' => 'pgsql', 'TENANT_PROVISIONING_CONNECTION' => 'pgsql'];
            foreach ([0, 1] as $number) {
                $worker = new Process([PHP_BINARY, base_path('../qa/concurrency-worker.php'), $folder, (string) $number], base_path(), $environment, timeout: 40);
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 25;
            while ((! is_file($folder.'/0-arrived.json') || ! is_file($folder.'/1-arrived.json')) && microtime(true) < $deadline) {
                usleep(10_000);
                clearstatcache();
            }
            $release = microtime(true);
            file_put_contents($folder.'/release', (string) $release);
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            }
            $traces = $responses = [];
            foreach ([0, 1] as $number) {
                $this->assertFileExists($folder.'/'.$number.'-arrived.json', 'BLOCKED: synchronization not established.');
                $traces[] = json_decode(file_get_contents($folder.'/'.$number.'-arrived.json'), true, flags: JSON_THROW_ON_ERROR);
                $responses[] = json_decode(file_get_contents($folder.'/'.$number.'-result.json'), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertNotSame($traces[0]['pid'], $traces[1]['pid']);
            foreach ($traces as $i => $trace) {
                $this->assertSame('pgsql', $trace['driver']);
                $this->assertSame($a['database'], $trace['database']);
                $this->assertLessThan($release, $trace['arrived']);
                $this->assertGreaterThan($release, $responses[$i]['finished']);
                $this->assertTrue($responses[$i]['central_restored']);
            }
            $pdo = PostgresTenancyFixture::connection($a['database']);
            $statuses = array_column($responses, 'status');
            sort($statuses);
            $this->assertSame([200, 422], $statuses, 'Exactly one mutually cyclic assignment must succeed.');
            $edges = $pdo->query('SELECT id, manager_employee_id FROM employees')->fetchAll(\PDO::FETCH_KEY_PAIR);
            $this->assertSame(1, count(array_filter($edges, fn ($manager) => $manager !== null)));
            $this->assertSame(1, (int) $pdo->query("SELECT count(*) FROM audit_logs WHERE action='employee.updated'")->fetchColumn());
            // Diagnose through the tenant manager, without changing any data.
            $cycles = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($a['client_id']), fn () => app(ReportingHierarchy::class)->cycles($a['company_id']));
            $this->assertSame([], $cycles);

            $client = PlatformClient::findOrFail($a['client_id']);
            $this->artisan('clients:reporting-cycles', ['client' => $client->client_code])->expectsOutputToContain('"cycles":[]')->assertSuccessful();
            $foreign = $fixture['companies']['B'];
            app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($foreign['client_id']), fn () => Employee::forceCreate([
                'id' => 7999, 'company_id' => $foreign['company_id'], 'employee_code' => 'EXCLUSIVE-B', 'first_name' => 'Foreign', 'last_name' => 'Manager', 'display_name' => 'Foreign Manager', 'status' => 'active']));
            app(TenantDatabaseManager::class)->run($client, function () use ($a) {
                Sanctum::actingAs(User::where('username', $a['login'])->firstOrFail());
                $employee = Employee::findOrFail(7001);
                $this->putJson('/api/employees/'.$employee->id, ['employee_code' => $employee->employee_code, 'first_name' => $employee->first_name,
                    'last_name' => $employee->last_name, 'status' => 'active', 'version' => $employee->version, 'manager_employee_id' => 7999])
                    ->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
            });

        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            DB::setDefaultConnection('pgsql');
            DB::purge('ten001_central');
            PostgresTenancyFixture::cleanup($database);
        }
    }
}
