<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class PostgresWorkflowConcurrencyTest extends TestCase
{
    protected bool $legacySchema = false;

    #[DataProvider('operations')]
    public function test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss(string $mode): void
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
            $ids = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($a['client_id']), function () use ($a, $mode) {
                $employee = Employee::findOrFail(7001);
                $employee->update(['status' => 'active', 'hire_date' => '2024-01-01', 'basic_salary' => '9000.00']);
                $actor = User::where('username', $a['login'])->firstOrFail();
                $record = AttendanceRecord::create(['company_id' => $a['company_id'], 'employee_id' => 7001,
                    'date' => '2026-11-10', 'check_in' => '09:00', 'check_out' => '18:00', 'status' => 'present', 'source' => 'manual']);
                $correction = AttendanceCorrectionRequest::create(['company_id' => $a['company_id'], 'employee_id' => 7001,
                    'attendance_record_id' => $record->id, 'date' => '2026-11-10', 'correction_type' => 'wrong_time',
                    'requested_check_in' => '08:00', 'requested_check_out' => '18:00', 'requested_status' => 'present',
                    'reason' => 'QA simultaneous decision', 'status' => 'pending', 'requested_by' => $actor->id]);
                $period = PayrollPeriod::create(['company_id' => $a['company_id'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);

                return ['mode' => $mode, 'client_id' => $a['client_id'], 'actor_id' => $actor->id, 'correction_id' => $correction->id,
                    'period_id' => $period->id, 'employee_payload' => ['employee_code' => $employee->employee_code,
                        'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'status' => 'active',
                        'updated_at' => $employee->updated_at->toISOString()]];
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
            $persisted = ['slips' => $pdo->query('SELECT employee_id, count(*) AS count FROM payslips GROUP BY employee_id')->fetchAll(\PDO::FETCH_ASSOC),
                'correction_events' => (int) $pdo->query("SELECT count(*) FROM audit_logs WHERE action='attendance_correction.approved'")->fetchColumn(),
                'phone' => $pdo->query('SELECT phone FROM employees WHERE id=7001')->fetchColumn()];
            $evidence = ['runtime' => 'Two PHP CLI Laravel processes with real PostgreSQL tenant; not PHP-FPM or queue', 'mode' => $mode,
                'release' => $release, 'traces' => $traces, 'responses' => $responses, 'persisted' => $persisted];
            file_put_contents(base_path('../reports/qa/raw/backend-concurrency-'.$mode.'.json'), json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $statuses = array_column($responses, 'status');
            if ($mode === 'payroll') {
                $this->assertNotEmpty($persisted['slips']);
                foreach ($persisted['slips'] as $row) {
                    $this->assertSame(1, (int) $row['count'], 'Duplicate payslips after concurrent run: '.json_encode($evidence));
                }
                $this->assertContains(200, $statuses);
                foreach ($statuses as $status) {
                    $this->assertContains($status, [200, 409, 422], 'A concurrent payroll request returned an unhandled server error: '.json_encode($evidence));
                }
            } elseif ($mode === 'correction') {
                $this->assertSame(1, $persisted['correction_events'], 'Correction must transition once: '.json_encode($evidence));
                sort($statuses);
                $this->assertSame([200, 422], $statuses);
            } else {
                $this->assertTrue(in_array(409, $statuses, true) || in_array(422, $statuses, true), 'Both stale same-field writes were acknowledged; one was silently overwritten: '.json_encode($evidence));
            }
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

    public static function operations(): array
    {
        return ['COR-008' => ['correction'], 'PAY-026' => ['payroll'], 'INT-006' => ['employee']];
    }
}
