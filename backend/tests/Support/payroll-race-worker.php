<?php

use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Independent PHP HTTP-kernel process; only guarded disposable PostgreSQL fixtures.
require_once __DIR__.'/../../../qa/runtime-profile.php';
if (PHP_SAPI !== 'cli' || getenv('HRM_POSTGRES_TEST') !== '1' || ! hrmQaWorkerEnvironmentMatches() || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    throw new RuntimeException('Refused non-QA database.');
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $folder, $number] = $argv;
if (! hrmQaWorkerDirectory($folder, 'payroll') || ! ctype_digit($number)) {
    throw new RuntimeException('Invalid worker');
}
$config = json_decode(file_get_contents($folder.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$f = $config['workers'][(int) $number];
$manager = app(TenantDatabaseManager::class);
$result = $manager->run(PlatformClient::findOrFail($f['client_id']), function () use ($app, $f, $folder, $number, $config) {
    Sanctum::actingAs(User::findOrFail($f['actor_id']));
    $connection = DB::connection();
    $wait = function (callable $ready) {
        $deadline = microtime(true) + 20;
        while (! $ready()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Barrier timed out');
            }
            usleep(10000);
            clearstatcache();
        }
    };
    $arrived = false;
    $connection->beforeExecuting(function ($sql) use (&$arrived, $folder, $number, $wait) {
        if (! $arrived && str_contains($sql, 'payroll_periods') && str_starts_with(strtolower($sql), 'select')) {
            $arrived = true;
            file_put_contents($folder.'/'.$number.'-ready', (string) getmypid());
            $wait(fn () => is_file($folder.'/release'));
        }
        if (str_contains(strtolower($sql), 'for update')) {
            file_put_contents($folder.'/'.$number.'-attempt', '1');
        }
    });
    $held = false;
    $connection->listen(function ($query) use (&$held, $config, $folder, $number, $wait) {
        if (! $held && str_contains($query->sql, 'payroll_periods') && str_contains(strtolower($query->sql), 'for update')) {
            $held = true;
            // Hold the winner until all competing HTTP requests finish, proving NOWAIT contention.
            if ($config['same_period']) {
                $wait(fn () => count(glob($folder.'/*-result.json')) === count($config['workers']) - 1);
            } else {
                file_put_contents($folder.'/'.$number.'-locked', '1');
                $wait(fn () => count(glob($folder.'/*-locked')) === count($config['workers']));
            }
        }
    });
    $request = Request::create('/api/payroll-periods/'.$f['period_id'].'/run', 'POST');
    $request->headers->set('Accept', 'application/json');
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return ['status' => $response->getStatusCode(), 'pid' => getmypid(), 'database' => $connection->selectOne('select current_database() as name')->name];
});
$result['restored'] = $manager->current() === null;
file_put_contents($folder.'/'.$number.'-result.json', json_encode($result, JSON_THROW_ON_ERROR));
