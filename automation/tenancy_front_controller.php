<?php

/** Test-only front controller: ordinary routes, with an opt-in DB-query barrier. */
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'fpm-fcgi' || getenv('TEN001_ENABLED') !== '1'
    || getenv('APP_ENV') !== 'local' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '55433'
    || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    http_response_code(503);
    exit('TEN-001 instrumentation requires its isolated local PHP-FPM environment.');
}
define('LARAVEL_START', microtime(true));
require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$request = Request::capture();
$traceId = $request->header('X-TEN001-Barrier');
$alias = $request->header('X-TEN001-Company');
$trace = null;
$path = null;
if (is_string($traceId) && preg_match('/\A[a-f0-9]{16}-(get|put)-[0-9]{3}\z/', $traceId)
    && in_array($alias, ['A', 'B'], true) && $request->is('api/employees/7001')
    && in_array($request->method(), ['GET', 'PUT'], true)) {
    $path = getenv('TEN001_STATE').'/barriers/'.$traceId.'-'.$alias.'.json';
    $trace = ['barrier' => $traceId, 'alias' => $alias, 'method' => $request->method(),
        'pid' => getmypid(), 'sapi' => PHP_SAPI, 'php_version' => PHP_VERSION, 'request_entered' => LARAVEL_START];
    $app->booted(function () use (&$trace, $path, $traceId) {
        $arrived = false;
        DB::listen(function (QueryExecuted $query) use (&$trace, &$arrived, $path, $traceId) {
            // Stop after normal route binding has queried the overlapping employee ID.
            if ($arrived || ! preg_match('/\bfrom\s+"?employees"?\b/i', $query->sql)) {
                return;
            }
            $arrived = true;
            $connection = $query->connection;
            $pdo = $connection->getPdo();
            $client = app(TenantDatabaseManager::class)->current();
            $trace += [
                'arrived' => microtime(true), 'connection' => DB::getDefaultConnection(),
                'driver' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
                'database' => $connection->getDriverName() === 'pgsql'
                    ? $pdo->query('SELECT current_database()')->fetchColumn() : $connection->getDatabaseName(),
                'client_id' => $client?->id, 'company_id' => $client?->company_id,
            ];
            $write = function () use (&$trace, $path) {
                file_put_contents($path.'.tmp', json_encode($trace, JSON_THROW_ON_ERROR), LOCK_EX);
                rename($path.'.tmp', $path);
            };
            $write();
            $release = getenv('TEN001_STATE').'/barriers/'.$traceId.'.release';
            $deadline = hrtime(true) + 20_000_000_000;
            while (! is_file($release) && hrtime(true) < $deadline) {
                usleep(10_000);
                clearstatcache(true, $release);
            }
            $trace['released'] = microtime(true);
            $trace['barrier_timed_out'] = ! is_file($release);
            $write();
        });
    });
}
$kernel = $app->make(Kernel::class);
try {
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
} finally {
    if ($trace !== null) {
        $trace['finished'] = microtime(true);
        $trace['status'] = isset($response) ? $response->getStatusCode() : 500;
        $trace['restored_connection'] = DB::getDefaultConnection();
        $trace['restored_client_id'] = app(TenantDatabaseManager::class)->current()?->id;
        file_put_contents($path.'.tmp', json_encode($trace, JSON_THROW_ON_ERROR), LOCK_EX);
        rename($path.'.tmp', $path);
    }
}
