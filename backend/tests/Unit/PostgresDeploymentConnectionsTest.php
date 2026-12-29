<?php

namespace Tests\Unit;

use Tests\TestCase;

class PostgresDeploymentConnectionsTest extends TestCase
{
    public function test_postgres_tenant_and_provisioning_connections_use_independent_credentials(): void
    {
        $environment = [
            'DATABASE_URL' => 'postgresql://platform@127.0.0.1/platform',
            'DB_HOST' => '127.0.0.2',
            'DB_PORT' => '55432',
            'TENANT_DB_USERNAME' => 'tenant_runtime',
            'TENANT_DB_PASSWORD' => 'tenant-test-password',
            'TENANT_PROVISIONER_DB_USERNAME' => 'tenant_provisioner',
            'TENANT_PROVISIONER_DB_PASSWORD' => 'provisioner-test-password',
            'TENANT_PROVISIONER_DB_DATABASE' => 'maintenance',
        ];
        $previous = $_SERVER;
        try {
            $_SERVER = array_replace($_SERVER, $environment);
            $connections = (require config_path('database.php'))['connections'];
        } finally {
            $_SERVER = $previous;
        }

        $this->assertSame($environment['DATABASE_URL'], $connections['pgsql']['url']);
        foreach (['pgsql_tenant', 'pgsql_provisioner'] as $name) {
            $this->assertNull($connections[$name]['url']);
            $this->assertSame('127.0.0.2', $connections[$name]['host']);
            $this->assertSame('55432', $connections[$name]['port']);
        }
        $this->assertSame('postgres', $connections['pgsql_tenant']['database']);
        $this->assertSame($environment['TENANT_DB_USERNAME'], $connections['pgsql_tenant']['username']);
        $this->assertSame($environment['TENANT_DB_PASSWORD'], $connections['pgsql_tenant']['password']);
        $this->assertSame('maintenance', $connections['pgsql_provisioner']['database']);
        $this->assertSame($environment['TENANT_PROVISIONER_DB_USERNAME'], $connections['pgsql_provisioner']['username']);
        $this->assertSame($environment['TENANT_PROVISIONER_DB_PASSWORD'], $connections['pgsql_provisioner']['password']);
    }
}
