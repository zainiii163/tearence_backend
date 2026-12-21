<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     * Configured separately in each environment; no implicit wildcard trust.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies = [];

    protected function setTrustedProxyIpAddresses(Request $request)
    {
        $proxies = config('trustedproxy.proxies', []);

        foreach ($proxies as $proxy) {
            $parts = explode('/', $proxy);
            $ip = $parts[0];
            $bits = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : 128;

            if (! filter_var($ip, FILTER_VALIDATE_IP)
                || count($parts) > 2
                || (isset($parts[1]) && (! ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > $bits))) {
                throw new \InvalidArgumentException('TRUSTED_PROXIES must contain explicit IP addresses or nonzero CIDR ranges.');
            }
        }

        // Bypass framework wildcard/hosting fallbacks, including when unset.
        $this->setTrustedProxyIpAddressesToSpecificIps($request, $proxies);
    }

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;
}
