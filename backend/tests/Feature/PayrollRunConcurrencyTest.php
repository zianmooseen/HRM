<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class PayrollRunConcurrencyTest extends TestCase
{
    protected bool $legacySchema = false;

    public function test_real_postgres_two_and_five_requests_and_independent_client_runs(): void
    {
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Requires guarded PostgreSQL infrastructure.');
        }
        $database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $workers = [];
            foreach (['A', 'B'] as $alias) {
                $f = $fixture['companies'][$alias];
                $workers[$alias] = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($f['client_id']), function () use ($f) {
                    Employee::findOrFail(7001)->update(['status' => 'active', 'basic_salary' => 9000]);
                    $period = PayrollPeriod::create(['company_id' => $f['company_id'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);

                    return ['client_id' => $f['client_id'], 'actor_id' => User::where('username', $f['login'])->value('id'), 'period_id' => $period->id];
                });
            }
            foreach ([2, 5] as $count) {
                $responses = $this->race($database, array_fill(0, $count, $workers['A']), true);
                $statuses = array_column($responses, 'status');
                sort($statuses);
                $this->assertSame([200, ...array_fill(0, $count - 1, 409)], $statuses);
                $this->assertCount($count, array_unique(array_column($responses, 'pid')));
                $pdo = PostgresTenancyFixture::connection($fixture['companies']['A']['database']);
                $this->assertSame(1, (int) $pdo->query('select count(*) from payslips')->fetchColumn());
                $this->assertSame(1, (int) $pdo->query('select count(*) from payslip_items')->fetchColumn());
                $this->assertSame($count === 2 ? 1 : 2, (int) $pdo->query("select count(*) from audit_logs where action='payroll_period.run'")->fetchColumn());
            }
            // Same period IDs in separate company/client databases must both succeed.
            $responses = $this->race($database, [$workers['A'], $workers['B']], false);
            $this->assertSame([200, 200], array_column($responses, 'status'));
            $this->assertCount(2, array_unique(array_column($responses, 'database')));
            foreach ($responses as $response) {
                $this->assertTrue($response['restored']);
            }
            // Two periods in one company also run independently.
            $other = app(TenantDatabaseManager::class)->run(PlatformClient::findOrFail($workers['A']['client_id']), fn () => PayrollPeriod::create([
                'company_id' => $fixture['companies']['A']['company_id'], 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'draft'])->id);
            $responses = $this->race($database, [$workers['A'], [...$workers['A'], 'period_id' => $other]], false);
            $this->assertSame([200, 200], array_column($responses, 'status'));
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('ten001_central');
            PostgresTenancyFixture::cleanup($database);
        }
    }

    private function race(string $database, array $workers, bool $samePeriod): array
    {
        $folder = '/private/tmp/hrm-payroll-race-'.bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        file_put_contents($folder.'/fixture.json', json_encode(['workers' => $workers, 'same_period' => $samePeriod]));
        $processes = [];
        try {
            foreach ($workers as $number => $worker) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/payroll-race-worker.php'), $folder, (string) $number], base_path(), [
                    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                    'HRM_POSTGRES_TEST' => '1', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55433',
                    'DB_DATABASE' => $database, 'DB_USERNAME' => 'hrm_qa', 'DB_PASSWORD' => 'hrm_qa_local_only', 'DATABASE_URL' => '',
                    'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array', 'APP_CONFIG_CACHE' => $folder.'/config.php',
                    'TENANT_TEMPLATE_CONNECTION' => 'pgsql', 'TENANT_PROVISIONING_CONNECTION' => 'pgsql',
                ], timeout: 40);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 25;
            while (count(glob($folder.'/*-ready')) < count($workers) && microtime(true) < $deadline) {
                usleep(10000);
                clearstatcache();
            }
            $this->assertCount(count($workers), glob($folder.'/*-ready'), 'All independent workers must reach barrier.');
            file_put_contents($folder.'/release', '1');
            $responses = [];
            foreach ($processes as $number => $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $responses[] = json_decode(file_get_contents($folder.'/'.$number.'-result.json'), true, flags: JSON_THROW_ON_ERROR);
            }

            return $responses;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }
}
