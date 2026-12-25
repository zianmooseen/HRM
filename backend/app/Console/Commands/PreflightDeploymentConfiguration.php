<?php

namespace App\Console\Commands;

use App\Support\DeploymentNetwork;
use Illuminate\Console\Command;

class PreflightDeploymentConfiguration extends Command
{
    protected $signature = 'config:deployment-preflight {--expected-environment= : Required Laravel environment for deployment}';

    protected $description = 'Validate frontend origin and trusted proxies before deployment';

    public function handle(): int
    {
        $expected = $this->option('expected-environment');
        if ($expected && (! in_array($expected, ['staging', 'production'], true) || ! app()->environment($expected))) {
            $this->error('The Laravel environment does not match the deployment target.');

            return self::FAILURE;
        }

        if ($expected && config('app.maintenance.driver') !== 'file') {
            $this->error('The single-Droplet deploy requires APP_MAINTENANCE_DRIVER=file.');

            return self::FAILURE;
        }

        if (collect(config('trustedproxy.proxies', []))->contains(fn (string $proxy): bool => ! DeploymentNetwork::validProxy($proxy))) {
            $this->error('TRUSTED_PROXIES must contain explicit IP addresses or bounded CIDR ranges.');

            return self::FAILURE;
        }

        if (! app()->environment(['local', 'testing']) && ! config('cors.configured_frontend_origin')) {
            $this->error('Set FRONTEND_URL to the HTTPS origin for this deployment.');

            return self::FAILURE;
        }

        $this->info('Deployment network configuration is valid.');

        return self::SUCCESS;
    }
}
