<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class OrganizationDeletionConcurrencyTest extends TestCase
{
    protected bool $legacySchema = false;

    #[DataProvider('races')]
    public function test_deletion_and_assignment_cannot_leave_a_dangling_reference(string $route, string $class, string $field, string $operation): void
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
            $ids = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($a['client_id']), function () use ($a, $route, $class, $field, $operation) {
                $resource = $class::create(['company_id' => $a['company_id'], 'name' => 'Race', 'title' => 'Race', 'code' => 'RACE', 'status' => 'active']);
                $employee = Employee::findOrFail(7001);
                $actor = User::where('username', $a['login'])->firstOrFail();
                $delete = ['method' => 'DELETE', 'url' => '/api/'.$route.'/'.$resource->id];
                $assign = match ($operation) {
                    'delete' => $delete,
                    'create' => ['method' => 'POST', 'url' => '/api/employees', 'payload' => ['employee_code' => 'NEW-RACE', 'first_name' => 'New', 'last_name' => 'Worker', 'status' => 'draft', $field => $resource->id]],
                    'department' => ['method' => 'POST', 'url' => '/api/departments', 'payload' => ['name' => 'Child', 'code' => 'CHILD', 'status' => 'active', $field => $resource->id]],
                    default => ['method' => 'PUT', 'url' => '/api/employees/'.$employee->id, 'payload' => ['employee_code' => $employee->employee_code,
                        'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'status' => $employee->status, 'version' => $employee->version, $field => $resource->id]],
                };

                return ['mode' => 'organization', 'organization_table' => $resource->getTable(), 'resource_id' => $resource->id,
                    'client_id' => $a['client_id'], 'actor_id' => $actor->id, 'requests' => [$delete, $assign]];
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
            if ($operation === 'delete') {
                sort($statuses);
                $this->assertSame([200, 404], $statuses);
            } else {
                $this->assertContains($statuses, [[200, 422], [409, $operation === 'update' ? 200 : 201]], 'One deletion or assignment must win intentionally.');
            }
            $resourceId = (int) $ids['resource_id'];
            $table = $ids['organization_table'];
            $deleted = (bool) $pdo->query("SELECT deleted_at IS NOT NULL FROM {$table} WHERE id={$resourceId}")->fetchColumn();
            $dependency = $operation === 'department' ? 'departments' : 'employees';
            $count = (int) $pdo->query("SELECT count(*) FROM {$dependency} WHERE {$field}={$resourceId}")->fetchColumn();
            $this->assertFalse($deleted && $count > 0, 'A referenced structure was deleted.');
            $action = match ($route) {
                'branches' => 'branch', 'departments' => 'department', default => 'job_title'
            };
            $statement = $pdo->prepare('SELECT count(*) FROM audit_logs WHERE action=? AND auditable_id=?');
            $statement->execute([$action.'.deleted', $resourceId]);
            $this->assertSame($deleted ? 1 : 0, (int) $statement->fetchColumn());
            // Independent foreign-tenant reads must see no deletion events from A.
            $foreign = $fixture['companies']['B'];
            $foreignPdo = PostgresTenancyFixture::connection($foreign['database']);
            $this->assertSame(0, (int) $foreignPdo->query("SELECT count(*) FROM audit_logs WHERE action LIKE '%.deleted'")->fetchColumn());
            $client = PlatformClient::findOrFail($a['client_id']);
            $foreignId = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($foreign['client_id']), fn () => Branch::forceCreate([
                'id' => 7999, 'company_id' => $foreign['company_id'], 'name' => 'Foreign', 'code' => 'EXCLUSIVE-B', 'status' => 'active']))->id;
            app(TenantDatabaseManager::class)->run($client, function () use ($a, $foreignId) {
                Sanctum::actingAs(User::where('username', $a['login'])->firstOrFail());
                $this->deleteJson('/api/branches/'.$foreignId)->assertNotFound();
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

    public static function races(): array
    {
        return [
            'branch assignment' => ['branches', Branch::class, 'branch_id', 'update'],
            'department assignment' => ['departments', Department::class, 'department_id', 'update'],
            'job title assignment' => ['job-titles', JobTitle::class, 'job_title_id', 'update'],
            'employee creation' => ['branches', Branch::class, 'branch_id', 'create'],
            'department creation' => ['branches', Branch::class, 'branch_id', 'department'],
            'duplicate deletion' => ['branches', Branch::class, 'branch_id', 'delete'],
        ];
    }
}
