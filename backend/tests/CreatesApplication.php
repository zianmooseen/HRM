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
            $connection = $app['config']->get('database.connections.pgsql');
            if ($app->environment() !== 'testing' || $app['config']->get('database.default') !== 'pgsql'
                || $connection['database'] !== 'hrm_phpunit_test' || (string) $connection['port'] !== '55433'
                || ! in_array($connection['host'], ['127.0.0.1', 'localhost'], true)) {
                throw new \RuntimeException('PostgreSQL tests require the isolated local hrm_phpunit_test database on port 55433.');
            }
        }

        if ($this->legacySchema) {
            $app['config']->set('tenancy.legacy_test_schema', true);
            $app->make('migrator')->path(database_path('migrations/client'));
        }

        return $app;
    }
}
