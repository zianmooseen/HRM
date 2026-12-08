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
if (PHP_SAPI !== 'cli' || getenv('HRM_POSTGRES_TEST') !== '1' || getenv('DB_PORT') !== '55433'
    || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    throw new RuntimeException('Concurrent worker refused non-QA environment.');
}
require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$folder = $argv[1];
$number = $argv[2];
if (! preg_match('/\A[01]\z/', $number) || ! str_starts_with($folder, '/private/tmp/hrm-leave-race-')) {
    throw new RuntimeException('Invalid controlled worker path.');
}
$f = json_decode(file_get_contents($folder.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$manager = app(TenantDatabaseManager::class);
$client = PlatformClient::findOrFail($f['client_id']);
$result = $manager->run($client, function () use ($app, $f, $folder, $number) {
    Sanctum::actingAs(User::findOrFail($f['actor_id']));
    $arrived = false;
    DB::listen(function (QueryExecuted $query) use (&$arrived, $folder, $number) {
        if ($arrived || ! preg_match('/\bfrom\s+"?leave_requests"?\b/i', $query->sql)) {
            return;
        }
        $arrived = true;
        $pdo = $query->connection->getPdo();
        $evidence = ['pid' => getmypid(), 'driver' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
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
    $request = Request::create('/api/leave-requests/'.$f['leave_id'].'/approve', 'POST');
    $request->headers->set('Accept', 'application/json');
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return ['status' => $response->getStatusCode(), 'finished' => microtime(true)];
});
$result['central_restored'] = DB::getDefaultConnection() === 'pgsql' && $manager->current() === null;
file_put_contents($folder.'/'.$number.'-result.json', json_encode($result, JSON_THROW_ON_ERROR));
