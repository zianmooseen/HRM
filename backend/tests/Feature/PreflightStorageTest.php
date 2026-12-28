<?php

namespace Tests\Feature;

use Tests\TestCase;

class PreflightStorageTest extends TestCase
{
    protected bool $legacySchema = false;

    public function test_storage_preflight_requires_private_s3_configuration(): void
    {
        config(['filesystems.default' => 'local']);
        $this->artisan('storage:preflight')
            ->expectsOutputToContain('must use the s3 driver')
            ->assertFailed();

        config([
            'filesystems.default' => 's3',
            'filesystems.disks.s3' => [
                'driver' => 's3',
                'key' => '',
                'secret' => '',
                'region' => 'us-west-004',
                'bucket' => '',
                'endpoint' => 'https://s3.us-west-004.backblazeb2.com',
                'visibility' => 'private',
                'use_path_style_endpoint' => false,
            ],
        ]);
        $this->artisan('storage:preflight')
            ->expectsOutputToContain('Missing private storage settings: AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_BUCKET')
            ->assertFailed();
    }

    public function test_storage_preflight_rejects_public_visibility_and_insecure_endpoints(): void
    {
        $settings = [
            'driver' => 's3',
            'key' => 'test-key-id',
            'secret' => 'test-application-key',
            'region' => 'us-west-004',
            'bucket' => 'hrm-staging-test',
            'endpoint' => 'http://s3.us-west-004.backblazeb2.com',
            'visibility' => 'private',
            'use_path_style_endpoint' => false,
        ];
        config(['filesystems.default' => 's3', 'filesystems.disks.s3' => $settings]);
        $this->artisan('storage:preflight')
            ->expectsOutputToContain('AWS_ENDPOINT must be an HTTPS origin')
            ->assertFailed();

        config([
            'filesystems.disks.s3.endpoint' => 'https://s3.us-west-004.backblazeb2.com',
            'filesystems.disks.s3.visibility' => 'public',
        ]);
        $this->artisan('storage:preflight')
            ->expectsOutputToContain('must use private visibility')
            ->assertFailed();
    }

    public function test_storage_preflight_accepts_private_backblaze_b2_settings(): void
    {
        config([
            'filesystems.default' => 's3',
            'filesystems.disks.s3' => [
                'driver' => 's3',
                'key' => 'test-key-id',
                'secret' => 'test-application-key',
                'region' => 'us-west-004',
                'bucket' => 'hrm-staging-test',
                'endpoint' => 'https://s3.us-west-004.backblazeb2.com',
                'visibility' => 'private',
                'use_path_style_endpoint' => false,
            ],
        ]);
        $this->artisan('storage:preflight')
            ->expectsOutputToContain('Private storage configuration is valid for disk [s3]')
            ->assertSuccessful();
    }
}
