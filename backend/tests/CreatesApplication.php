<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        if (env('HRM_POSTGRES_TEST') === '1') {
            $profile = require __DIR__.'/../../qa/runtime-config.php';
            $connection = $app['config']->get('database.connections.pgsql');
            if ($app->environment() !== 'testing' || $app['config']->get('database.default') !== 'pgsql'
                || $connection['database'] !== $profile['DB_DATABASE'] || (string) $connection['port'] !== $profile['DB_PORT']
                || $connection['host'] !== $profile['DB_HOST'] || $connection['username'] !== $profile['DB_USERNAME']
                || ! empty($connection['url'])) {
                throw new \RuntimeException('PostgreSQL tests require the isolated loopback QA database profile.');
            }
        }

        if ($this->legacySchema) {
            $app['config']->set('tenancy.legacy_test_schema', true);
            $app->make('migrator')->path(database_path('migrations/client'));
        }

        return $app;
    }
}
