<?php

namespace Tests\Feature;

use App\Models\BuySellAdvert;
use App\Models\BuySellCategory;
use App\Services\PublicSeoRenderer;
use App\Services\PublicSeoService;
use App\Services\PublicSitemapService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicSeoTest extends TestCase
{
    use DatabaseTransactions;

    public function test_missing_legacy_urls_are_404_and_known_aliases_redirect(): void
    {
        $seo = app(PublicSeoService::class);
        foreach (['/ads-detail/missing-'.Str::uuid(), '/listing/index/missing-'.Str::uuid(), '/category/missing-'.Str::uuid()] as $path) {
            $data = $seo->describe($path);
            $this->assertSame(404, $data['status']);
            $this->assertSame('noindex, follow', $data['robots']);
        }
        foreach (['/index.php' => '/', '/category/resorts-travel' => '/resorts-travel', '/help/laws-regulations' => '/help/ads-policies'] as $path => $target) {
            $data = $seo->describe($path);
            $this->assertSame(301, $data['status']);
            $this->assertSame($target, $data['redirect']);
            $this->assertSame('https://worldwideadverts.info'.$target, $data['canonical']);
        }
    }

    public function test_valid_legacy_adverts_are_preserved_but_pending_and_expired_are_not(): void
    {
        $slug = 'oak-cabinet-'.Str::random(12);
        $id = \Illuminate\Support\Facades\DB::table('listing')->insertGetId([
            'customer_id' => \App\Models\Customer::value('customer_id'),
            'title' => 'Oak cabinet', 'slug' => $slug, 'description' => 'Solid oak cabinet.',
            'status' => 'active', 'approval_status' => 'approved', 'end_date' => now()->addDay()->toDateString(),
        ], 'listing_id');
        $seo = app(PublicSeoService::class);
        $this->assertSame(200, $seo->describe('/ads-detail/'.$slug)['status']);
        $this->assertSame('/ads-detail/'.$slug, $seo->describe('/listing/index/'.$slug)['redirect']);
        \Illuminate\Support\Facades\DB::table('listing')->where('listing_id', $id)->update(['approval_status' => 'pending']);
        $this->assertSame(404, $seo->describe('/ads-detail/'.$slug)['status']);
        \Illuminate\Support\Facades\DB::table('listing')->where('listing_id', $id)->update(['approval_status' => 'approved', 'end_date' => now()->subDay()->toDateString()]);
        $this->assertSame(404, $seo->describe('/ads-detail/'.$slug)['status']);
    }

    private function advert(array $extra = []): BuySellAdvert
    {
        return BuySellAdvert::forceCreate($extra + [
            'title' => 'Oak dining table '.Str::random(6), 'description' => 'A solid oak dining table with four chairs.',
            'category_id' => BuySellCategory::value('id'), 'condition' => 'good', 'price' => 125, 'currency' => 'GBP',
            'country' => 'United Kingdom', 'seller_name' => 'Private Seller', 'seller_email' => 'seller@example.test',
            'status' => 'active', 'item_type' => 'for_sale', 'images' => ['https://images.unsplash.com/photo-1617806118233-18e1de247200'],
            'expires_at' => now()->addDays(20),
        ]);
    }

    public function test_home_template_is_unchanged_and_non_home_canonicals_are_correct(): void
    {
        $seo = app(PublicSeoService::class);
        $renderer = app(PublicSeoRenderer::class);
        $template = file_get_contents(base_path('../frontend/public/index.html'));
        $this->assertSame($template, $renderer->render($template, $seo->describe('/')));
        $html = $renderer->render($template, $seo->describe('/jobs'));
        $this->assertStringContainsString('<link rel="canonical" href="https://worldwideadverts.info/jobs">', $html);
        $this->assertStringContainsString('<title>Jobs | Worldwide Adverts</title>', $html);
        $this->assertStringNotContainsString('name="keywords"', $html);
        $this->assertSame(1, substr_count($html, 'rel="canonical"'));
        $this->assertStringContainsString('seo-home-baseline', $html);
    }

    public function test_pilot_html_contains_real_links_and_handles_live_updates_without_a_build(): void
    {
        $ad = $this->advert();
        $seo = app(PublicSeoService::class);
        $hub = $seo->describe('/buy-sell');
        $this->assertStringContainsString('<h1', $hub['content']);
        $this->assertStringContainsString(e($ad->title), $hub['content']);
        $this->assertStringContainsString('/item/'.$ad->id, $hub['content']);
        $item = $seo->describe($seo->listingPath('item', $ad));
        $this->assertSame(200, $item['status']);
        $this->assertStringContainsString('125.00', $item['content']);
        $this->assertSame('Product', $item['schemas'][1]['@type']);
        $ad->update(['title' => 'Updated dining table']);
        $this->assertStringContainsString('Updated dining table', $seo->describe('/item/'.$ad->id)['content']);
        $ad->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(404, $seo->describe('/item/'.$ad->id)['status']);
        $this->assertStringNotContainsString('Updated dining table', $seo->describe('/buy-sell')['content']);
    }

    public function test_private_pending_demo_and_missing_listings_are_not_indexable(): void
    {
        $seo = app(PublicSeoService::class);
        $pending = $this->advert(['status' => 'pending']);
        $demo = $this->advert(['title' => 'Demo oak table']);
        foreach ([$pending->id, $demo->id, 'does-not-exist'] as $key) {
            $data = $seo->describe('/item/'.$key);
            $this->assertSame(404, $data['status']);
            $this->assertSame('noindex, follow', $data['robots']);
            $this->assertSame([], $data['schemas']);
        }
        $this->assertSame('noindex, follow', $seo->describe('/dashboard')['robots']);
        $this->assertSame('noindex, follow', $seo->describe('/jobs', ['search' => 'developer'])['robots']);
        $this->assertSame('index, follow', $seo->describe('/jobs', ['utm_source' => 'email'])['robots']);
        $this->assertSame('https://worldwideadverts.info/jobs', $seo->describe('/jobs', ['page' => 2])['canonical']);
    }

    public function test_sitemaps_include_only_eligible_listings_and_use_actual_dates(): void
    {
        $live = $this->advert();
        $expired = $this->advert(['expires_at' => now()->subDay()]);
        $demo = $this->advert(['title' => 'Sample dining table']);
        $pending = $this->advert(['status' => 'pending']);
        $map = app(PublicSitemapService::class)->xml('sitemap-item.xml');
        $this->assertNotFalse(simplexml_load_string($map));
        $this->assertStringContainsString($live->id, $map);
        foreach ([$expired, $demo, $pending] as $ad) { $this->assertStringNotContainsString($ad->id, $map); }
        $this->assertStringContainsString($live->updated_at->toAtomString(), $map);
        $live->delete();
        $this->assertStringNotContainsString($live->id, app(PublicSitemapService::class)->xml('sitemap-item.xml'));
    }

    public function test_subcategories_and_expiry_agree_in_the_public_api_and_html(): void
    {
        $parent = BuySellCategory::forceCreate(['name' => 'Furniture '.Str::random(8), 'slug' => Str::random(12), 'is_active' => 1, 'level' => 1]);
        $child = BuySellCategory::forceCreate(['name' => 'Tables '.Str::random(8), 'slug' => Str::random(12), 'parent_id' => $parent->id, 'is_active' => 1, 'level' => 2]);
        $live = $this->advert(['category_id' => $parent->id, 'subcategory_id' => $child->id]);
        $expired = $this->advert(['category_id' => $parent->id, 'subcategory_id' => $child->id, 'expires_at' => now()->subDay()]);
        $this->assertContains($live->id, BuySellAdvert::active()->byCategory($child->id)->pluck('id')->all());
        $this->assertNotContains($expired->id, BuySellAdvert::active()->byCategory($parent->id)->pluck('id')->all());
        $html = app(PublicSeoService::class)->describe('/buy-sell/category/'.$child->id)['content'];
        $this->assertStringContainsString(e($live->title), $html);
        $this->assertStringNotContainsString(e($expired->title), $html);
    }

    public function test_metadata_api_never_returns_seller_contact_fields_or_html(): void
    {
        $ad = $this->advert();
        $response = $this->getJson('/api/v1/public-seo?path=/item/'.$ad->id)->assertOk();
        $this->assertArrayNotHasKey('content', $response->json());
        $this->assertArrayNotHasKey('seller_email', $response->json());
        $this->assertStringNotContainsString('seller@example.test', $response->getContent());
    }

    public function test_html_and_json_cannot_be_broken_by_a_listing_title(): void
    {
        $ad = $this->advert(['title' => 'Table $99 </title><script>alert(1)</script>']);
        $data = app(PublicSeoService::class)->describe('/item/'.$ad->id);
        $html = app(PublicSeoRenderer::class)->render('<html><head><title>Base</title></head><body><div id="root"></div></body></html>', $data);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('$99', $html);
        $this->assertStringContainsString('\\u003C', $html);
    }
}
