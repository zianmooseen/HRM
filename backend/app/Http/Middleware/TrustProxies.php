<?php

namespace App\Http\Middleware;

use App\Support\DeploymentNetwork;
use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO;

    protected function setTrustedProxyIpAddresses(Request $request)
    {
        $proxies = array_values(array_filter(config('trustedproxy.proxies', []), DeploymentNetwork::validProxy(...)));
        $this->setTrustedProxyIpAddressesToSpecificIps($request, $proxies);
    }
}
