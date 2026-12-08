<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class PostgresLeaveConcurrencyTest extends TestCase
{
    protected bool $legacySchema = false;

    public function test_two_concurrent_approvals_debit_one_day_exactly_once(): void
    {
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Requires guarded QA PostgreSQL and two independent PHP application processes.');
        }
        $database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        $folder = '/private/tmp/hrm-leave-race-'.bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        $workers = [];
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $a = $fixture['companies']['A'];
            $client = PlatformClient::findOrFail($a['client_id']);
            $ids = app(TenantDatabaseManager::class)->run($client, function () use ($a) {
                Employee::findOrFail(7001)->update(['status' => 'active', 'hire_date' => '2024-01-01']);
                $type = LeaveType::where('code', 'annual_leave')->firstOrFail();
                $actor = User::where('username', $a['login'])->firstOrFail();
                $leave = LeaveRequest::create(['company_id' => $a['company_id'], 'employee_id' => 7001,
                    'leave_type_id' => $type->id, 'start_date' => '2026-11-20', 'end_date' => '2026-11-20',
                    'total_days' => 1, 'working_days' => 1, 'status' => 'pending', 'requested_by' => $actor->id,
                    'day_calculation_json' => ['working_days_by_year' => ['2026' => 1]]]);
                EmployeeLeaveBalance::create(['company_id' => $a['company_id'], 'employee_id' => 7001,
                    'leave_type_id' => $type->id, 'leave_year' => 2026, 'accrued_days' => 30,
                    'pending_days' => 1, 'used_days' => 0, 'closing_balance' => 29]);

                return ['client_id' => $a['client_id'], 'actor_id' => $actor->id, 'leave_id' => $leave->id];
            });
            file_put_contents($folder.'/fixture.json', json_encode($ids, JSON_THROW_ON_ERROR));
            chmod($folder.'/fixture.json', 0600);
            $environment = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                'HRM_POSTGRES_TEST' => '1', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55433',
                'DB_DATABASE' => $database, 'DB_USERNAME' => 'hrm_qa', 'DB_PASSWORD' => 'hrm_qa_local_only',
                'DATABASE_URL' => '', 'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
                'MAIL_MAILER' => 'array', 'APP_CONFIG_CACHE' => $folder.'/config.php',
                'TENANT_TEMPLATE_CONNECTION' => 'pgsql', 'TENANT_PROVISIONING_CONNECTION' => 'pgsql'];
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
                $this->assertTrue($worker->isSuccessful(), 'Worker infrastructure failed: '.$worker->getErrorOutput());
            }
            $traces = $responses = [];
            foreach ([0, 1] as $number) {
                $this->assertFileExists($folder.'/'.$number.'-arrived.json', 'Concurrency is BLOCKED if the barrier cannot be established.');
                $traces[] = json_decode(file_get_contents($folder.'/'.$number.'-arrived.json'), true, flags: JSON_THROW_ON_ERROR);
                $responses[] = json_decode(file_get_contents($folder.'/'.$number.'-result.json'), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertNotSame($traces[0]['pid'], $traces[1]['pid']);
            foreach ($traces as $index => $trace) {
                $this->assertSame('pgsql', $trace['driver']);
                $this->assertSame($a['database'], $trace['database']);
                $this->assertLessThan($release, $trace['arrived']);
                $this->assertGreaterThan($release, $responses[$index]['finished']);
                $this->assertTrue($responses[$index]['central_restored']);
            }
            $pdo = PostgresTenancyFixture::connection($a['database']);
            $balance = $pdo->query('SELECT used_days, pending_days, closing_balance FROM employee_leave_balances WHERE employee_id=7001')->fetch(\PDO::FETCH_ASSOC);
            $approvedEvents = (int) $pdo->query("SELECT count(*) FROM leave_request_status_events WHERE status='approved'")->fetchColumn();
            $evidence = ['runtime' => 'Two independent PHP CLI Laravel application processes; not PHP-FPM or a queue worker',
                'release' => $release, 'traces' => $traces, 'responses' => $responses, 'persisted_balance' => $balance,
                'approved_events' => $approvedEvents, 'expected' => ['used_days' => '1.00', 'pending_days' => '0.00', 'closing_balance' => '29.00', 'approved_events' => 1]];
            file_put_contents(base_path('../reports/qa/raw/backend-leave-concurrency.json'), json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $statuses = array_column($responses, 'status');
            sort($statuses);
            $this->assertSame([200, 422], $statuses, 'One approval must win; the second must reject. Persisted balance: '.json_encode($balance));
            $this->assertSame('1.00', $balance['used_days']);
            $this->assertSame(1, $approvedEvents);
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
