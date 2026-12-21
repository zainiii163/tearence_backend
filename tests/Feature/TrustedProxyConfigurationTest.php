<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustedProxyConfigurationTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_AWS_ELB);
        parent::tearDown();
    }

    private function inspect(string $remote, string $forwarded = '198.51.100.42'): array
    {
        $request = Request::create('http://origin.example.test/', 'GET', [], [], [], [
            'REMOTE_ADDR' => $remote,
            'HTTP_X_FORWARDED_FOR' => $forwarded,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_HOST' => 'untrusted.example.test',
        ]);

        return (new TrustProxies)->handle($request, fn (Request $request) => [
            $request->ip(), $request->isSecure(), $request->getPort(), $request->getHost(),
        ]);
    }

    public function test_empty_configuration_ignores_forwarded_headers(): void
    {
        config(['trustedproxy.proxies' => []]);
        $this->assertSame(['203.0.113.10', false, 80, 'origin.example.test'], $this->inspect('203.0.113.10'));
    }

    public function test_configured_proxy_accepts_client_and_tls_headers_but_not_host(): void
    {
        config(['trustedproxy.proxies' => ['10.20.1.0/24']]);
        $this->assertSame(['198.51.100.42', true, 443, 'origin.example.test'], $this->inspect('10.20.1.12'));
        $this->assertSame(['203.0.113.10', false, 80, 'origin.example.test'], $this->inspect('203.0.113.10'));
    }

    public function test_explicit_multi_hop_and_ipv6_configuration(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1', '10.20.1.0/24', '2001:db8:1::/64']]);
        $this->assertSame('198.51.100.42', $this->inspect('127.0.0.1', '198.51.100.42, 10.20.1.12')[0]);
        $this->assertSame('198.51.100.42', $this->inspect('2001:db8:1::12')[0]);
    }

    public function test_configuration_changes_do_not_leave_stale_trust(): void
    {
        config(['trustedproxy.proxies' => ['10.20.1.0/24']]);
        $this->assertTrue($this->inspect('10.20.1.12')[1]);
        config(['trustedproxy.proxies' => []]);
        $this->assertFalse($this->inspect('10.20.1.12')[1]);
    }

    public function test_wildcards_and_invalid_ranges_are_rejected(): void
    {
        foreach (['*', '**', '0.0.0.0/0', '::/0', '10.0.0.1/33', '2001:db8::/129', 'proxy.example.test'] as $proxy) {
            config(['trustedproxy.proxies' => [$proxy]]);
            try {
                $this->inspect('203.0.113.10');
                $this->fail('Invalid proxy configuration was accepted.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('TRUSTED_PROXIES', $exception->getMessage());
            }
        }
    }
}
