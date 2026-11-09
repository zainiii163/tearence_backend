<?php

namespace Tests\Feature;

use App\Services\BusinessSaleDraftService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The Businesses for Sale helper reads a public website and notes, never internal addresses. */
class BusinessSaleDraftTest extends TestCase
{
    public function test_it_fills_the_form_from_a_website_and_notes_and_reports_what_is_missing(): void
    {
        Http::fake(['93.184.216.34/*' => Http::response(
            '<html><head><title>Corner Bakery | Fresh bread in Leeds</title><meta name="description" content="Family bakery with two ovens and a loyal customer base."></head><body>Contact info@cornerbakery.test</body></html>',
            200
        )]);

        $result = app(BusinessSaleDraftService::class)->draft('http://93.184.216.34/', 'Bakery shop, trading for 12 years, asking £85,000, Leeds, United Kingdom');

        $this->assertSame('Corner Bakery', $result['fields']['title']);
        $this->assertSame('physical', $result['fields']['business_sale_type']);
        $this->assertSame(12, $result['fields']['years_trading']);
        $this->assertSame('info@cornerbakery.test', $result['fields']['email']);
        $this->assertContains('website', $result['source']);
        $this->assertContains('annual_profit', $result['missing']);
        $this->assertArrayNotHasKey('annual_profit', $result['fields']);
    }

    public function test_internal_addresses_are_never_fetched(): void
    {
        Http::fake();
        $service = app(BusinessSaleDraftService::class);

        foreach (['http://127.0.0.1/', 'http://192.168.1.5/', 'http://10.0.0.2', 'http://localhost/', 'file:///etc/passwd', 'ftp://example.test'] as $bad) {
            $this->assertNull($service->safeUrl($bad), $bad);
        }
        $service->draft('http://127.0.0.1/admin', null);
        Http::assertNothingSent();
    }

    public function test_the_endpoint_needs_a_website_or_notes(): void
    {
        $this->postJson('/api/v1/ai-post-assistant/business-draft', [])->assertStatus(401);
    }
}
