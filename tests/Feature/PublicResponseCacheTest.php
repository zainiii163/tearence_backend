<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PublicResponseCacheTest extends TestCase
{
    public function test_public_endpoint_is_cached_and_sends_cache_headers(): void
    {
        Cache::flush();
        $first = $this->getJson('/api/v1/advertiser-leads/config');
        $first->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->assertStringContainsString('max-age=600', $first->headers->get('Cache-Control'));

        $second = $this->getJson('/api/v1/advertiser-leads/config');
        $second->assertOk()->assertHeader('X-Cache', 'HIT');
        $this->assertSame($first->getContent(), $second->getContent());
    }

    public function test_requests_with_a_token_skip_the_cache(): void
    {
        Cache::flush();
        $this->getJson('/api/v1/advertiser-leads/config');
        $response = $this->withHeaders(['Authorization' => 'Bearer x'])->getJson('/api/v1/advertiser-leads/config');
        $response->assertOk();
        $this->assertNull($response->headers->get('X-Cache'));
    }
}
