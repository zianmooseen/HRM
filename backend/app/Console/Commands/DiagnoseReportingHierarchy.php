<?php

namespace App\Console\Commands;

use App\Models\PlatformClient;
use App\Services\Employees\ReportingHierarchy;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Console\Command;

class DiagnoseReportingHierarchy extends Command
{
    protected $signature = 'clients:reporting-cycles {client : Client sign-in code}';

    protected $description = 'Read-only reporting-cycle diagnosis for one client (employee IDs only)';

    public function handle(TenantDatabaseManager $databases, ReportingHierarchy $hierarchy): int
    {
        $client = PlatformClient::where('client_code', $this->argument('client'))->first();
        if (! $client || $client->provisioning_status !== 'ready') {
            $this->error('Select a provisioned client.');

            return self::FAILURE;
        }
        $cycles = $databases->run($client, fn () => $hierarchy->cycles($client->company_id));
        $this->line(json_encode(['client_code' => $client->client_code, 'cycles' => $cycles], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
