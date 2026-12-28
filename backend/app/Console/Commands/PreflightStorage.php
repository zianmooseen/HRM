<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class PreflightStorage extends Command
{
    protected $signature = 'storage:preflight
        {--disk= : Filesystem disk to check (defaults to FILESYSTEM_DISK)}
        {--probe : Write, read, check anonymous denial, and delete a temporary object}';

    protected $description = 'Validate private S3-compatible storage configuration and optionally test bucket access';

    public function handle(): int
    {
        $disk = (string) ($this->option('disk') ?: config('filesystems.default', 'local'));
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $disk)) {
            $this->error('The filesystem disk name is invalid.');

            return self::FAILURE;
        }

        $config = config("filesystems.disks.{$disk}");
        if (! is_array($config)) {
            $this->error("Filesystem disk [{$disk}] is not configured.");

            return self::FAILURE;
        }
        if (($config['driver'] ?? null) !== 's3') {
            $this->error("Filesystem disk [{$disk}] must use the s3 driver.");

            return self::FAILURE;
        }
        if ($disk === 'public' || ($config['visibility'] ?? 'private') === 'public') {
            $this->error("Filesystem disk [{$disk}] must use private visibility.");

            return self::FAILURE;
        }

        $missing = [];
        foreach ([
            'key' => 'AWS_ACCESS_KEY_ID',
            'secret' => 'AWS_SECRET_ACCESS_KEY',
            'region' => 'AWS_DEFAULT_REGION',
            'bucket' => 'AWS_BUCKET',
        ] as $field => $environment) {
            if (! is_string($config[$field] ?? null) || trim($config[$field]) === '') {
                $missing[] = $environment;
            }
        }
        if ($missing !== []) {
            $this->error('Missing private storage settings: '.implode(', ', $missing).'.');

            return self::FAILURE;
        }

        $endpoint = $config['endpoint'] ?? null;
        if ($endpoint !== null && $endpoint !== '') {
            $parts = is_string($endpoint) ? parse_url($endpoint) : false;
            if (! is_array($parts)
                || ($parts['scheme'] ?? null) !== 'https'
                || empty($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'])
                || isset($parts['fragment'])
                || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
                $this->error('AWS_ENDPOINT must be an HTTPS origin without a path, query, or credentials.');

                return self::FAILURE;
            }
        }

        if (! $this->option('probe')) {
            $this->info("Private storage configuration is valid for disk [{$disk}].");

            return self::SUCCESS;
        }

        return $this->probe($disk, $config);
    }

    private function probe(string $disk, array $config): int
    {
        try {
            $storage = Storage::build([...$config, 'visibility' => 'private', 'throw' => true]);
        } catch (Throwable $error) {
            $this->error('Private storage preflight failed: '.$error->getMessage());

            return self::FAILURE;
        }

        $path = 'storage-preflight/'.Str::uuid().'.txt';
        $payload = 'HRM private storage preflight '.Str::uuid();
        $deleted = false;

        try {
            if (! $storage->put($path, $payload, ['visibility' => 'private'])) {
                $this->error('Private storage refused the upload probe.');

                return self::FAILURE;
            }

            $downloaded = $storage->get($path);
            if (! is_string($downloaded) || ! hash_equals(hash('sha256', $payload), hash('sha256', $downloaded))) {
                $this->error('The downloaded probe bytes do not match the uploaded bytes.');

                return self::FAILURE;
            }
            $this->line('Upload and download verified (SHA-256 '.hash('sha256', $payload).').');

            $status = Http::withoutRedirecting()->timeout(10)->get($this->anonymousUrl($config, $path))->status();
            if (in_array($status, [200, 206], true)) {
                $this->error('Anonymous download returned HTTP '.$status.'. Make the bucket private before continuing.');

                return self::FAILURE;
            }
            if (! in_array($status, [401, 403, 404], true)) {
                $this->error('Anonymous download returned unexpected HTTP '.$status.'.');

                return self::FAILURE;
            }
            $this->line('Anonymous access denied (HTTP '.$status.').');

            if (! $storage->delete($path)) {
                $this->error('Private storage refused the deletion probe.');

                return self::FAILURE;
            }
            $deleted = true;
            if ($storage->exists($path)) {
                $this->error('The probe object still exists after deletion.');

                return self::FAILURE;
            }
            $this->line('Deletion verified.');
            $this->info("Private S3-compatible storage preflight passed for disk [{$disk}].");

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Private storage preflight failed: '.$error->getMessage());

            return self::FAILURE;
        } finally {
            if (! $deleted) {
                try {
                    $storage->delete($path);
                } catch (Throwable) {
                    // Cleanup is best effort when the probe already failed.
                }
            }
        }
    }

    private function anonymousUrl(array $config, string $path): string
    {
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
        $endpoint = rtrim((string) ($config['endpoint'] ?? ''), '/');
        if ($endpoint === '') {
            $endpoint = 'https://s3.'.trim((string) $config['region']).'.amazonaws.com';
        }
        if ((bool) ($config['use_path_style_endpoint'] ?? false)) {
            return $endpoint.'/'.rawurlencode((string) $config['bucket']).'/'.$encodedPath;
        }

        $parts = parse_url($endpoint);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return ($parts['scheme'] ?? 'https').'://'.rawurlencode((string) $config['bucket']).'.'.($parts['host'] ?? '').$port.'/'.$encodedPath;
    }
}
