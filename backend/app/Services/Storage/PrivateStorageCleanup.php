<?php

namespace App\Services\Storage;

use App\Models\StorageCleanupTask;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class PrivateStorageCleanup
{
    private const MAX_ATTEMPTS = 5;

    public function queue(Connection $connection, int $companyId, string $disk, string $path): void
    {
        $task = StorageCleanupTask::on($connection->getName())->firstOrCreate(
            ['disk' => $disk, 'path' => $path],
            ['company_id' => $companyId, 'available_at' => now()],
        );

        $connection->afterCommit(function () use ($task): void {
            try {
                $this->process($task);
            } catch (Throwable $error) {
                report($error);
            }
        });
    }

    public function discardUpload(Connection $connection, int $companyId, string $disk, string $path): void
    {
        try {
            $this->queue($connection, $companyId, $disk, $path);
        } catch (Throwable $error) {
            // The original persistence error still needs to reach the caller if the DB is unavailable.
            report($error);
            try {
                $this->deleteObject($disk, $path);
            } catch (Throwable $storageError) {
                report($storageError);
            }
        }
    }

    public function process(StorageCleanupTask $task): void
    {
        $task->getConnection()->transaction(function () use ($task): void {
            $locked = $task->newQuery()->lockForUpdate()->findOrFail($task->id);
            if ($locked->status !== 'pending' || $locked->available_at->isFuture()) {
                return;
            }

            try {
                $this->deleteObject($locked->disk, $locked->path);
            } catch (Throwable $error) {
                $attempts = $locked->attempts + 1;
                $terminal = $attempts >= self::MAX_ATTEMPTS;
                $locked->update([
                    'status' => $terminal ? 'failed' : 'pending',
                    'attempts' => $attempts,
                    'available_at' => now()->addMinutes(2 ** $attempts),
                    'last_error_type' => get_class($error),
                ]);
                if ($terminal) {
                    Log::warning('Private storage cleanup exhausted retries.', ['task_id' => $locked->id, 'company_id' => $locked->company_id]);
                }

                return;
            }

            $locked->update(['status' => 'completed', 'attempts' => $locked->attempts + 1,
                'completed_at' => now(), 'last_error_type' => null]);
        });
    }

    private function deleteObject(string $diskName, string $path): void
    {
        // Flysystem's delete operation is idempotent for missing objects on local and S3 disks.
        if (! Storage::disk($diskName)->delete($path)) {
            throw new RuntimeException('Private storage refused object deletion.');
        }
    }
}
