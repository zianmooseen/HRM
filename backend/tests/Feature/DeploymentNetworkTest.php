<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use App\Support\DeploymentNetwork;
use Illuminate\Http\Request;
use Tests\TestCase;

class DeploymentNetworkTest extends TestCase
{
    public function test_frontend_origin_rules_distinguish_local_and_hosted_environments(): void
    {
        $this->assertSame('http://localhost:3000', DeploymentNetwork::frontendOrigin('http://localhost:3000', true));
        $this->assertSame('https://hrm.example.test', DeploymentNetwork::frontendOrigin('https://hrm.example.test:443/', false));
        foreach ([null, 'https://localhost', 'https://127.0.0.1:3000', 'http://hrm.example.test', 'https://hrm.example.test/path'] as $url) {
            $this->assertNull(DeploymentNetwork::frontendOrigin($url, false));
        }
    }

    public function test_preflight_requires_an_explicit_hosted_origin_and_bounded_proxy_addresses(): void
    {
        $this->app->instance('env', 'staging');
        config(['cors.configured_frontend_origin' => null]);
        $this->artisan('config:deployment-preflight')->assertExitCode(1);

        $this->app->instance('env', 'production');
        config(['cors.configured_frontend_origin' => 'https://hrm.example.test', 'trustedproxy.proxies' => ['0.0.0.0/0']]);
        $this->artisan('config:deployment-preflight')->assertExitCode(1);
        config(['trustedproxy.proxies' => ['10.10.0.0/24', '2001:db8::1']]);
        $this->artisan('config:deployment-preflight')->assertExitCode(0);
    }

    public function test_direct_and_trusted_proxy_requests_keep_the_expected_client_and_scheme(): void
    {
        $middleware = new TrustProxies;
        $forwarded = ['HTTP_X_FORWARDED_FOR' => '192.0.2.44', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        $direct = Request::create('http://hrm.example.test/', server: ['REMOTE_ADDR' => '192.0.2.23', ...$forwarded]);
        $proxied = Request::create('http://hrm.example.test/', server: ['REMOTE_ADDR' => '10.10.0.5', ...$forwarded]);
        config(['trustedproxy.proxies' => ['10.10.0.0/24']]);

        try {
            $this->assertSame(['192.0.2.23', false], $middleware->handle($direct, fn ($request) => [$request->ip(), $request->isSecure()]));
            $this->assertSame(['192.0.2.44', true], $middleware->handle($proxied, fn ($request) => [$request->ip(), $request->isSecure()]));
        } finally {
            Request::setTrustedProxies([], 0);
        }
    }
}
