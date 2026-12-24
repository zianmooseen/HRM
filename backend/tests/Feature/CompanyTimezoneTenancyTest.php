<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PlatformClient;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PostgresTenancyFixture;
use Tests\TestCase;

class CompanyTimezoneTenancyTest extends TestCase
{
    protected bool $legacySchema = false;

    public function test_timezones_come_from_the_active_client_not_stale_platform_metadata(): void
    {
        if (getenv('HRM_POSTGRES_TEST') !== '1') {
            $this->markTestSkipped('Requires guarded QA PostgreSQL.');
        }
        $database = 'hrm_ten001_'.bin2hex(random_bytes(8));
        try {
            $fixture = PostgresTenancyFixture::create($database);
            $databases = app(TenantDatabaseManager::class);
            foreach (['A' => 'UTC', 'B' => 'America/New_York'] as $alias => $timezone) {
                $client = PlatformClient::findOrFail($fixture['companies'][$alias]['client_id']);
                $databases->run($client, fn () => Company::findOrFail($client->company_id)->update(['timezone' => $timezone]));
            }
            Sanctum::actingAs(User::where('username', 'ten001.operator')->firstOrFail());
            $rows = $this->getJson('/api/organization-scope')->assertOk()->json('data.companies');
            $timezones = array_column($rows, 'timezone', 'id');
            $this->assertSame('UTC', $timezones[$fixture['companies']['A']['company_id']]);
            $this->assertSame('America/New_York', $timezones[$fixture['companies']['B']['company_id']]);
            $this->assertNull($databases->current());
            $a = $fixture['companies']['A'];
            $databases->run(PlatformClient::findOrFail($a['client_id']), function () use ($a): void {
                Sanctum::actingAs(User::where('username', $a['login'])->firstOrFail());
                $rows = $this->getJson('/api/me')->assertOk()->json('data.user.companies');
                $this->assertCount(1, $rows);
                $this->assertSame($a['company_id'], $rows[0]['id']);
                $this->assertSame('UTC', $rows[0]['timezone']);
            });
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('ten001_central');
            PostgresTenancyFixture::cleanup($database);
        }
    }
}
