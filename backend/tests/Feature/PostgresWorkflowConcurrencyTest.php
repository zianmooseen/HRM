<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PlatformClient;
use App\Models\User;
use App\Models\WpsPayrollBatch;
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
        $folder = PostgresTenancyFixture::workerPath('leave');
        mkdir($folder, 0700);
        $workers = [];
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $a = $fixture['companies']['A'];
            $ids = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($a['client_id']), function () use ($a, $mode) {
                $employee = Employee::findOrFail(7001);
                $employee->update(['status' => 'active', 'hire_date' => '2024-01-01', 'basic_salary' => '9000.00']);
                $actor = User::where('username', $a['login'])->firstOrFail();
                if ($mode === 'termination') {
                    $request = ['url' => '/api/employees/'.$employee->id.'/termination', 'method' => 'POST',
                        'payload' => ['termination_date' => '2026-11-10', 'termination_type' => 'contract_end']];

                    return ['mode' => 'organization', 'client_id' => $a['client_id'], 'actor_id' => $actor->id,
                        'organization_table' => 'employees', 'requests' => [$request, $request]];
                }
                if (in_array($mode, ['wps-proof', 'wps-batch'], true)) {
                    $period = PayrollPeriod::create(['company_id' => $a['company_id'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'approved']);
                    $batch = WpsPayrollBatch::create(['company_id' => $a['company_id'], 'payroll_period_id' => $period->id,
                        'batch_number' => 'QA-WPS-RACE', 'status' => 'submitted', 'salary_month' => '2026-11', 'file_format' => 'sif',
                        'provider' => 'generic', 'record_count' => 0, 'total_amount' => 0]);
                    $proof = $batch->proofs()->create(['company_id' => $a['company_id'], 'payroll_period_id' => $period->id,
                        'proof_type' => 'manual_reference', 'transaction_reference' => 'SYNTHETIC-REF', 'status' => 'uploaded', 'uploaded_by' => $actor->id]);
                    $path = $mode === 'wps-proof' ? '/api/wps-transfer-proofs/'.$proof->id.'/verify' : '/api/wps-payroll-batches/'.$batch->id.'/status';

                    return ['mode' => 'organization', 'client_id' => $a['client_id'], 'actor_id' => $actor->id,
                        'organization_table' => $mode === 'wps-proof' ? 'wps_transfer_proofs' : 'wps_payroll_batches',
                        'requests' => [
                            ['url' => $path, 'method' => 'POST', 'payload' => ['status' => $mode === 'wps-proof' ? 'verified' : 'accepted']],
                            ['url' => $path, 'method' => 'POST', 'payload' => ['status' => 'rejected', 'notes' => 'QA proof rejected', 'rejection_reason' => 'QA batch rejected']],
                        ]];
                }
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
                        'version' => $employee->version]];
            });
            file_put_contents($folder.'/fixture.json', json_encode($ids, JSON_THROW_ON_ERROR));
            chmod($folder.'/fixture.json', 0600);
            $environment = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                ...PostgresTenancyFixture::workerEnvironment($database),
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
            if ($mode === 'termination') {
                $statuses = array_column($responses, 'status');
                sort($statuses);
                $persisted = [
                    'settlements' => (int) $pdo->query('SELECT count(*) FROM employee_terminations WHERE employee_id=7001')->fetchColumn(),
                    'audits' => (int) $pdo->query("SELECT count(*) FROM audit_logs WHERE action='employee_termination.created'")->fetchColumn(),
                    'employee_status' => $pdo->query('SELECT status FROM employees WHERE id=7001')->fetchColumn(),
                ];
                PostgresTenancyFixture::writeEvidence('backend-concurrency-termination.json', [
                    'release' => $release, 'traces' => $traces, 'responses' => $responses, 'persisted' => $persisted,
                ]);
                $this->assertSame([201, 409], $statuses);
                $this->assertSame(['settlements' => 1, 'audits' => 1, 'employee_status' => 'terminated'], $persisted);

                return;
            }
            if (in_array($mode, ['wps-proof', 'wps-batch'], true)) {
                $statuses = array_column($responses, 'status');
                sort($statuses);
                $this->assertSame([200, $mode === 'wps-proof' ? 409 : 422], $statuses);
                $batch = $pdo->query('SELECT status, proof_status FROM wps_payroll_batches')->fetch(\PDO::FETCH_ASSOC);
                $period = $pdo->query('SELECT wps_status FROM payroll_periods')->fetchColumn();
                if ($mode === 'wps-proof') {
                    $proof = $pdo->query('SELECT status FROM wps_transfer_proofs')->fetchColumn();
                    $this->assertContains($proof, ['verified', 'rejected']);
                    $this->assertSame($proof, $batch['proof_status']);
                    $action = 'wps_transfer_proof.verified';
                } else {
                    $this->assertContains($batch['status'], ['accepted', 'rejected']);
                    $this->assertSame($batch['status'].'_by_provider', $period);
                    $action = 'wps_payroll_batch.status_updated';
                }
                $audit = $pdo->prepare('SELECT count(*) FROM audit_logs WHERE action = ?');
                $audit->execute([$action]);
                $this->assertSame(1, (int) $audit->fetchColumn());

                return;
            }
            $persisted = ['slips' => $pdo->query('SELECT employee_id, count(*) AS count FROM payslips GROUP BY employee_id')->fetchAll(\PDO::FETCH_ASSOC),
                'correction_events' => (int) $pdo->query("SELECT count(*) FROM audit_logs WHERE action='attendance_correction.approved'")->fetchColumn(),
                'phone' => $pdo->query('SELECT phone FROM employees WHERE id=7001')->fetchColumn()];
            $evidence = ['runtime' => 'Two PHP CLI Laravel processes with real PostgreSQL tenant; not PHP-FPM or queue', 'mode' => $mode,
                'release' => $release, 'traces' => $traces, 'responses' => $responses, 'persisted' => $persisted];
            PostgresTenancyFixture::writeEvidence('backend-concurrency-'.$mode.'.json', $evidence);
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
        return ['COR-008' => ['correction'], 'PAY-026' => ['payroll'], 'INT-006' => ['employee'],
            'EOS concurrent duplicate submission' => ['termination'], 'WPS concurrent proof review' => ['wps-proof'], 'WPS concurrent batch status' => ['wps-batch']];
    }
}
