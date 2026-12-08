<?php

namespace Tests\Feature;

use App\Models\SponsoredAdvert;
use App\Services\PublicSeoRenderer;
use App\Services\PublicSeoService;
use App\Services\PublicSitemapService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicSeoHubContentTest extends TestCase
{
    use DatabaseTransactions;

    private function business(array $overrides = []): SponsoredAdvert
    {
        $slug = 'test-biz-'.Str::lower(Str::random(10));
        return SponsoredAdvert::create(array_merge([
            'title' => 'Online news platform for sale', 'slug' => $slug,
            'description' => 'A profitable online news platform with a loyal readership.',
            'advert_type' => 'business', 'city' => 'London', 'country' => 'GB', 'phone' => '+44 7000 000000',
            'seller_name' => 'Test Seller', 'email' => 'seller@example.org', 'website' => 'https://seller.example.org',
            'price' => 20000, 'currency' => 'USD', 'sponsorship_price' => 0, 'is_active' => 1, 'payment_status' => 'paid',
            'sponsorship_end_date' => now()->addMonths(3),
        ], $overrides));
    }

    public function test_sections_without_a_list_still_send_a_heading_summary_and_links(): void
    {
        $seo = app(PublicSeoService::class);
        foreach (['classifieds-ads', 'business', 'events-venues', 'resorts-travel', 'funding', 'donations', 'paid-adverts',
            'sponsored-adverts', 'featured-adverts', 'promoted-adverts', 'stores', 'software', 'images', 'affiliates', 'blog'] as $hub) {
            $data = $seo->describe('/'.$hub);
            $this->assertSame(200, $data['status'], $hub);
            $this->assertStringContainsString('<h1', $data['content'], $hub);
            $this->assertStringContainsString(e(config('public_seo.hub_intros.'.$hub)), $data['content'], $hub);
            $this->assertStringContainsString('href="/jobs"', $data['content'], $hub);
            $this->assertStringContainsString('Help and safety', $data['content'], $hub);
            $this->assertSame('', $seo->describe('/'.$hub, ['search' => 'a'])['content'], $hub);
        }
        foreach (['/about/about-us', '/help/ads-policies', '/help/privacy-policy'] as $path) {
            $content = $seo->describe($path)['content'];
            $this->assertStringContainsString('<h1', $content, $path);
            $this->assertStringContainsString('href="/books"', $content, $path);
        }
    }

    public function test_list_pages_have_a_summary_and_links_to_other_sections(): void
    {
        $seo = app(PublicSeoService::class);
        foreach (['jobs', 'property', 'vehicles', 'services', 'books', 'buy-sell'] as $hub) {
            $content = $seo->describe('/'.$hub)['content'];
            $this->assertStringContainsString(e(config('public_seo.hub_intros.'.$hub)), $content, $hub);
            $this->assertStringContainsString('href="/events-venues"', $content, $hub);
        }
    }

    public function test_home_ships_a_summary_inside_root_and_other_pages_replace_it(): void
    {
        $template = file_get_contents(base_path('../frontend/public/index.html'));
        $this->assertStringContainsString('<main id="home-seo"><h1>Worldwide Adverts</h1>', $template);
        $this->assertStringContainsString('href="/businesses-for-sale"', $template);
        $this->assertStringNotContainsString('<div id="root"></div>', $template);

        $seo = app(PublicSeoService::class);
        $renderer = app(PublicSeoRenderer::class);
        $this->assertSame($template, $renderer->render($template, $seo->describe('/')));

        $html = $renderer->render($template, $seo->describe('/funding'));
        $this->assertStringNotContainsString('home-seo', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<h1 class="text-2xl font-bold">Funding</h1>', $html);
    }

    public function test_old_home_address_redirects_to_the_home_page(): void
    {
        $data = app(PublicSeoService::class)->describe('/home.htm');
        $this->assertSame(301, $data['status']);
        $this->assertSame('/', $data['redirect']);
    }

    public function test_businesses_for_sale_are_listed_with_details_but_without_contact_details(): void
    {
        $seo = app(PublicSeoService::class);
        $biz = $this->business();
        $other = $this->business(['title' => 'Handmade soap shop', 'advert_type' => 'standard']);

        $hub = $seo->describe('/businesses-for-sale');
        $this->assertSame(200, $hub['status']);
        $this->assertStringContainsString('Online news platform for sale', $hub['content']);
        $this->assertStringContainsString('href="/businesses-for-sale/'.$biz->slug.'"', $hub['content']);
        $this->assertStringNotContainsString('Handmade soap shop', $hub['content']);

        $detail = $seo->describe('/businesses-for-sale/'.$biz->slug);
        $this->assertSame(200, $detail['status']);
        $this->assertSame('https://worldwideadverts.info/businesses-for-sale/'.$biz->slug, $detail['canonical']);
        $this->assertStringContainsString('<h1 class="text-2xl font-bold">Online news platform for sale</h1>', $detail['content']);
        $this->assertStringContainsString('profitable online news platform', $detail['content']);
        $this->assertStringContainsString('USD 20000', $detail['content']);
        foreach (['seller@example.org', '+44 7000 000000', 'seller.example.org'] as $private) {
            $this->assertStringNotContainsString($private, $detail['content']);
        }
        $this->assertSame(404, $seo->describe('/businesses-for-sale/'.$other->slug)['status']);

        $xml = app(PublicSitemapService::class)->xml('sitemap-businesses-for-sale.xml');
        $this->assertStringContainsString('/businesses-for-sale/'.$biz->slug, $xml);
        $this->assertStringNotContainsString($other->slug, $xml);
        $this->assertStringContainsString('sitemap-businesses-for-sale.xml', app(PublicSitemapService::class)->xml('sitemap.xml'));
    }

    public function test_businesses_for_sale_drop_out_when_the_paid_period_ends_or_payment_is_missing(): void
    {
        $seo = app(PublicSeoService::class);
        $ended = $this->business(['sponsorship_end_date' => now()->subDay()]);
        $unpaid = $this->business(['payment_status' => 'pending']);
        $inactive = $this->business(['is_active' => 0]);
        foreach ([$ended, $unpaid, $inactive] as $row) {
            $this->assertSame(404, $seo->describe('/businesses-for-sale/'.$row->slug)['status']);
            $this->assertStringNotContainsString($row->slug, $seo->describe('/businesses-for-sale')['content']);
            $this->assertStringNotContainsString($row->slug, app(PublicSitemapService::class)->xml('sitemap-businesses-for-sale.xml') ?? '');
        }
    }

    public function test_demo_businesses_are_not_published_to_search_engines(): void
    {
        $demo = $this->business(['title' => 'Example demo business']);
        $this->assertSame(404, app(PublicSeoService::class)->describe('/businesses-for-sale/'.$demo->slug)['status']);
    }
}
