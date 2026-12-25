<?php

namespace App\Console\Commands;

use App\Models\PlatformClient;
use App\Models\StorageCleanupTask;
use App\Services\Storage\PrivateStorageCleanup;
use App\Services\Tenancy\SchemaLayout;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CleanupPrivateStorage extends Command
{
    protected $signature = 'storage:cleanup-private {--limit=100 : Maximum due cleanup tasks per tenant}';

    protected $description = 'Retry due private object deletions in each ready tenant database';

    public function handle(TenantDatabaseManager $tenancy, PrivateStorageCleanup $cleanup): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The cleanup limit must be between 1 and 1000.');

            return self::INVALID;
        }

        $process = function () use ($cleanup, $limit): void {
            StorageCleanupTask::query()->where('status', 'pending')->where('available_at', '<=', now())
                ->orderBy('available_at')->orderBy('id')->limit($limit)->get()->each($cleanup->process(...));
        };

        if (SchemaLayout::legacyTestSchema()) {
            $process();

            return self::SUCCESS;
        }

        $failed = false;
        PlatformClient::on(config('tenancy.central_connection', DB::getDefaultConnection()))
            ->where('provisioning_status', 'ready')->whereNull('maintenance_at')->eachById(function (PlatformClient $client) use ($tenancy, $process, &$failed): void {
                try {
                    $tenancy->run($client, $process);
                } catch (Throwable $error) {
                    report($error);
                    $this->error('Private storage cleanup could not process client '.$client->id.'.');
                    $failed = true;
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
