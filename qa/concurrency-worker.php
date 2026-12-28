<?php

use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Backend-only independent application process. Authentication uses the standard
// Sanctum test fixture; this tests transaction/state behavior, not HTTP login.
require_once __DIR__.'/runtime-profile.php';
if (PHP_SAPI !== 'cli' || getenv('HRM_POSTGRES_TEST') !== '1' || ! hrmQaWorkerEnvironmentMatches()
    || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    throw new RuntimeException('Concurrent worker refused non-QA environment.');
}
require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = $argv[1];
$number = $argv[2];
if (! preg_match('/\A[01]\z/', $number) || ! hrmQaWorkerDirectory($folder, 'leave')) {
    throw new RuntimeException('Invalid controlled worker path.');
}
$f = json_decode(file_get_contents($folder.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$mode = $f['mode'] ?? 'leave';
if (! in_array($mode, ['leave', 'correction', 'payroll', 'employee', 'organization'], true)) {
    throw new RuntimeException('Unknown QA concurrency mode.');
}
$manager = app(TenantDatabaseManager::class);
$client = PlatformClient::findOrFail($f['client_id']);
$result = $manager->run($client, function () use ($app, $f, $folder, $number, $mode) {
    Sanctum::actingAs(User::findOrFail($f['actor_ids'][$number] ?? $f['actor_id']));
    $arrived = false;
    $table = match ($mode) {
        'organization' => $f['organization_table'],
        'correction' => 'attendance_correction_requests',
        'payroll' => 'payroll_periods',
        'employee' => 'employees',
        default => 'leave_requests',
    };
    DB::listen(function (QueryExecuted $query) use (&$arrived, $folder, $number, $table, $mode) {
        if ($arrived || ! preg_match('/\bfrom\s+"?'.$table.'"?\b/i', $query->sql)) {
            return;
        }
        $arrived = true;
        $pdo = $query->connection->getPdo();
        $evidence = ['mode' => $mode, 'pid' => getmypid(), 'driver' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
            'database' => $pdo->query('SELECT current_database()')->fetchColumn(), 'arrived' => microtime(true)];
        file_put_contents($folder.'/'.$number.'-arrived.tmp', json_encode($evidence, JSON_THROW_ON_ERROR));
        rename($folder.'/'.$number.'-arrived.tmp', $folder.'/'.$number.'-arrived.json');
        $deadline = microtime(true) + 20;
        while (! is_file($folder.'/release') && microtime(true) < $deadline) {
            usleep(10_000);
            clearstatcache(true, $folder.'/release');
        }
        if (! is_file($folder.'/release')) {
            throw new RuntimeException('Synchronization barrier timed out.');
        }
    });
    $url = match ($mode) {
        'organization' => $f['requests'][$number]['url'],
        'correction' => '/api/attendance-correction-requests/'.($f['correction_ids'][$number] ?? $f['correction_id']).'/'.($f['decisions'][$number] ?? 'approve'),
        'payroll' => '/api/payroll-periods/'.$f['period_id'].'/run',
        'employee' => '/api/employees/'.($f['employee_ids'][$number] ?? 7001),
        default => '/api/leave-requests/'.($f['leave_ids'][$number] ?? $f['leave_id']).'/'.($f['decisions'][$number] ?? 'approve'),
    };
    $payload = $mode === 'employee' ? [...($f['employee_payloads'][$number] ?? $f['employee_payload']), 'phone' => 'QA-RACE-'.$number] : ['rejection_reason' => 'Concurrent QA decision'];
    $method = $mode === 'employee' ? 'PUT' : 'POST';
    if ($mode === 'organization') {
        $method = $f['requests'][$number]['method'];
        $payload = $f['requests'][$number]['payload'] ?? [];
    }
    $request = Request::create($url, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    $request->headers->set('Accept', 'application/json');
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return ['status' => $response->getStatusCode(), 'finished' => microtime(true)];
});
$result['central_restored'] = DB::getDefaultConnection() === 'pgsql' && $manager->current() === null;
file_put_contents($folder.'/'.$number.'-result.json', json_encode($result, JSON_THROW_ON_ERROR));
