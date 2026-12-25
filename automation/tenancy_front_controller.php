<?php

/** Test-only front controller: ordinary routes, with an opt-in DB-query barrier. */
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../qa/runtime-profile.php';
if (PHP_SAPI !== 'fpm-fcgi' || getenv('TEN001_ENABLED') !== '1'
    || getenv('APP_ENV') !== 'local' || ! hrmQaWorkerEnvironmentMatches()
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
if (defined('HRM_QA_BROWSER_FIXTURE') && $request->isMethod('POST') && $request->is('api/documents')) {
    $app->booted(function () {
        \Illuminate\Support\Facades\Event::listen('eloquent.creating: '.\App\Models\Document::class, function ($document) {
            if ($document->original_file_name === 'qa-hrm016-reject-metadata.pdf') {
                throw new RuntimeException('QA controlled document metadata failure');
            }
        });
    });
}
$requestId = $request->header('X-HRM-QA-Request-ID');
$timings = is_string($requestId) && preg_match('/\A[a-f0-9]{32}\z/', $requestId);
$sample = ['queries' => 0, 'pgsql_ms' => 0.0, 'tenant_enter_ms' => 0.0, 'tenant_restore_ms' => 0.0];
$entered = hrtime(true);
if ($timings) {
    $record = static function (string $phase, array $extra = []) use ($requestId): void {
        file_put_contents(getenv('TEN001_STATE').'/laravel-timings.jsonl', json_encode([
            'id' => $requestId, 'phase' => $phase, 'pid' => getmypid(), 'at' => microtime(true), ...$extra,
        ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    };
    $record('enter');
    $app->booting(function () use ($app, &$sample) {
        $app->singleton(TenantDatabaseManager::class, function () use (&$sample) {
            return new class($sample) extends TenantDatabaseManager {
                public function __construct(private array &$sample) {}

                public function run(\App\Models\PlatformClient $client, Closure $callback, bool $provisioning = false): mixed
                {
                    $start = hrtime(true);
                    $finished = null;
                    try {
                        return parent::run($client, function () use ($callback, $start, &$finished) {
                            $this->sample['tenant_enter_ms'] += (hrtime(true) - $start) / 1e6;
                            try {
                                return $callback();
                            } finally {
                                $finished = hrtime(true);
                            }
                        }, $provisioning);
                    } finally {
                        if ($finished === null) {
                            $this->sample['tenant_enter_ms'] += (hrtime(true) - $start) / 1e6;
                        } else {
                            $this->sample['tenant_restore_ms'] += (hrtime(true) - $finished) / 1e6;
                        }
                    }
                }
            };
        });
    });
    $app->booted(function () use (&$sample, $record) {
        $record('booted');
        DB::listen(function (QueryExecuted $query) use (&$sample) {
            if ($query->connection->getDriverName() === 'pgsql') {
                $sample['queries']++;
                $sample['pgsql_ms'] += $query->time;
            }
        });
    });
}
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
    if ($timings) {
        $record('finish', ['status' => isset($response) ? $response->getStatusCode() : 500,
            'ms' => (hrtime(true) - $entered) / 1e6, ...$sample]);
    }
    if ($trace !== null) {
        $trace['finished'] = microtime(true);
        $trace['status'] = isset($response) ? $response->getStatusCode() : 500;
        $trace['restored_connection'] = DB::getDefaultConnection();
        $trace['restored_client_id'] = app(TenantDatabaseManager::class)->current()?->id;
        file_put_contents($path.'.tmp', json_encode($trace, JSON_THROW_ON_ERROR), LOCK_EX);
        rename($path.'.tmp', $path);
    }
}
