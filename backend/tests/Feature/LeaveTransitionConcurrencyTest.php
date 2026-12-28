<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PlatformClient;
use App\Models\Role;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class LeaveTransitionConcurrencyTest extends TestCase
{
    protected bool $legacySchema = false;

    public static function decisions(): array
    {
        return ['approve twice' => ['approve'], 'approve versus reject' => ['mixed'], 'approve versus employee cancel' => ['cancel'], 'shared entitlement' => ['different'], 'sick leave pay once' => ['sick']];
    }

    #[DataProvider('decisions')]
    public function test_concurrent_leave_decisions(string $mode): void
    {
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Requires guarded QA PostgreSQL and two independent PHP application processes.');
        }
        $database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        $folder = PostgresTenancyFixture::workerPath('leave');
        mkdir($folder, 0700);
        $workers = [];
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $a = $fixture['companies']['A'];
            $client = PlatformClient::findOrFail($a['client_id']);
            $ids = app(TenantDatabaseManager::class)->run($client, function () use ($a, $mode) {
                Employee::findOrFail(7001)->update(['status' => 'active', 'hire_date' => '2024-01-01', 'basic_salary' => 9000]);
                $type = LeaveType::where('code', $mode === 'sick' ? 'sick_leave' : 'annual_leave')->firstOrFail();
                $actor = User::where('username', $a['login'])->firstOrFail();
                $otherActor = $actor;
                if ($mode === 'cancel') {
                    $otherActor = User::factory()->create();
                    $otherActor->roles()->attach(Role::where('slug', 'employee')->firstOrFail()->id, [
                        'company_id' => $a['company_id'], 'scope' => 'self',
                    ]);
                    Employee::findOrFail(7001)->update(['user_id' => $otherActor->id]);
                }
                $leave = LeaveRequest::create(['company_id' => $a['company_id'], 'employee_id' => 7001,
                    'leave_type_id' => $type->id, 'start_date' => '2026-11-20', 'end_date' => '2026-11-20',
                    'total_days' => 1, 'working_days' => 1, 'status' => 'pending', 'requested_by' => $actor->id,
                    'day_calculation_json' => ['working_days_by_year' => ['2026' => 1]]]);
                if ($mode === 'sick') {
                    $document = Document::create(['company_id' => $a['company_id'], 'employee_id' => 7001, 'document_type' => 'medical_certificate',
                        'title' => 'QA report', 'original_file_name' => 'qa.pdf', 'disk' => 'local', 'path' => 'qa.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 20]);
                    $leave->update(['medical_certificate_document_id' => $document->id]);
                }
                $second = $leave;
                if ($mode === 'different') {
                    $second = $leave->replicate();
                    $second->fill(['start_date' => '2026-11-21', 'end_date' => '2026-11-21']);
                    $second->save();
                }
                EmployeeLeaveBalance::create(['company_id' => $a['company_id'], 'employee_id' => 7001,
                    'leave_type_id' => $type->id, 'leave_year' => 2026, 'accrued_days' => $mode === 'different' ? 1 : 30,
                    'pending_days' => $mode === 'different' ? 0 : 1, 'used_days' => 0, 'closing_balance' => 29]);

                return ['client_id' => $a['client_id'], 'actor_id' => $actor->id, 'actor_ids' => [$actor->id, $otherActor->id], 'leave_id' => $leave->id, 'leave_ids' => [$leave->id, $second->id], 'decisions' => ['approve', match ($mode) { 'mixed' => 'reject', 'cancel' => 'cancel', default => 'approve' }]];
            });
            file_put_contents($folder.'/fixture.json', json_encode($ids, JSON_THROW_ON_ERROR));
            chmod($folder.'/fixture.json', 0600);
            $environment = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                ...PostgresTenancyFixture::workerEnvironment($database),
                'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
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
            $decisionEvents = (int) $pdo->query("SELECT count(*) FROM leave_request_status_events WHERE status IN ('approved', 'rejected', 'cancelled')")->fetchColumn();
            $decisionAudits = (int) $pdo->query("SELECT count(*) FROM audit_logs WHERE action IN ('leave_request.approved', 'leave_request.rejected', 'leave_request.cancelled')")->fetchColumn();
            $payItems = (int) $pdo->query('SELECT count(*) FROM leave_pay_calculation_items')->fetchColumn();
            $approvedEvents = (int) $pdo->query("SELECT count(*) FROM leave_request_status_events WHERE status='approved'")->fetchColumn();
            $evidence = ['runtime' => 'Two independent PHP CLI Laravel application processes; not PHP-FPM or a queue worker',
                'release' => $release, 'traces' => $traces, 'responses' => $responses, 'persisted_balance' => $balance,
                'approved_events' => $approvedEvents, 'expected' => ['used_days' => '1.00', 'pending_days' => '0.00', 'closing_balance' => '29.00', 'approved_events' => 1]];

            $statuses = array_column($responses, 'status');
            sort($statuses);
            if ($mode === 'cancel') {
                $this->assertSame($approvedEvents ? [200, 409] : [200, 422], $statuses);
                $state = $pdo->query('SELECT status FROM leave_requests WHERE id='.(int) $ids['leave_id'])->fetchColumn();
                $this->assertSame($approvedEvents ? 'approved' : 'cancelled', $state);
            } else {
                $this->assertSame([200, 422], $statuses, 'One approval must win; the second must reject. Persisted balance: '.json_encode($balance));
            }
            $this->assertSame(1, $decisionEvents);
            $this->assertSame(1, $decisionAudits);
            $this->assertSame($approvedEvents === 1 ? '1.00' : '0.00', $balance['used_days']);
            $this->assertSame('0.00', $balance['pending_days']);
            $this->assertSame($mode === 'sick' ? 1 : 0, $payItems);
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
