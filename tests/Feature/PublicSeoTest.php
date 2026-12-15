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

    public function test_fixed_price_rental_vehicles_do_not_claim_to_be_product_sales(): void
    {
        $vehicle = new \App\Models\Vehicle([
            'title' => 'Volvo delivery truck', 'advert_type' => 'rental', 'price_type' => 'fixed',
            'price' => 150, 'currency' => 'GBP', 'main_image' => 'https://example.com/truck.jpg',
        ]);
        $data = ['description' => 'A delivery truck.', 'image' => 'https://example.com/truck.jpg', 'canonical' => 'https://worldwideadverts.info/vehicles/123'];
        $market = app(\App\Services\PublicMarketplaceService::class);
        $this->assertSame([], $market->schemas('vehicles', $vehicle, $data));
        $vehicle->advert_type = 'sale';
        $this->assertSame('Product', $market->schemas('vehicles', $vehicle, $data)[0]['@type']);
    }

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

    public function test_all_marketplace_hubs_and_categories_have_crawlable_content(): void
    {
        $seo = app(PublicSeoService::class);
        $market = app(\App\Services\PublicMarketplaceService::class);
        $xml = app(PublicSitemapService::class)->xml('sitemap-categories.xml');
        foreach (['jobs', 'property', 'vehicles', 'services', 'books'] as $hub) {
            $data = $seo->describe('/'.$hub);
            $this->assertSame(200, $data['status']);
            $this->assertStringContainsString('<h1', $data['content']);
            $this->assertStringContainsString('Help and safety', $data['content']);
            foreach (array_slice($market->categories($hub), 0, 2) as $category) {
                $path = '/'.$hub.'/category/'.rawurlencode($category['key']);
                $data = $seo->describe($path);
                $this->assertSame(200, $data['status']);
                $this->assertStringContainsString(e($category['name']), $data['content']);
                $this->assertStringContainsString($path, $xml);
            }
            $this->assertSame('', $seo->describe('/'.$hub, ['search' => 'a'])['content']);
        }
        $this->assertSame(404, $seo->describe('/books/category/unknown-'.Str::uuid())['status']);
    }

    public function test_job_html_schema_and_sitemap_follow_expiry_and_exclude_examples(): void
    {
        $job = \App\Models\Job::forceCreate([
            'user_id' => \App\Models\Customer::value('customer_id'),
            'category_id' => \App\Models\JobCategory::value('id'),
            'title' => 'Cabinet maker', 'slug' => 'cabinet-maker-'.Str::random(12),
            'description' => 'Build cabinets in our workshop.', 'requirements' => 'Two years of woodworking experience.',
            'company_logo' => 'https://images.unsplash.com/photo-1519389950473-47ba0277781c',
            'company_name' => 'Oak Workshop', 'application_email' => 'jobs@oak.example',
            'work_type' => 'full_time', 'experience_level' => 'mid', 'country' => 'United Kingdom', 'city' => 'York',
            'status' => 'active', 'is_active' => true, 'expires_at' => now()->addDays(10), 'posted_at' => now()->subDay(),
            'is_remote' => false, 'remote_available' => false,
        ]);
        $seo = app(PublicSeoService::class);
        $path = $seo->listingPath('jobs', $job);
        $data = $seo->describe($path);
        $this->assertStringContainsString('Two years of woodworking experience.', $data['content']);
        $this->assertSame($job->company_logo, $data['image']);
        $schema = collect($data['schemas'])->firstWhere('@type', 'JobPosting');
        $this->assertNotNull($schema);
        $this->assertSame($job->expires_at->toAtomString(), $schema['validThrough']);
        $this->assertStringContainsString('Oak Workshop', $data['content']);
        $this->assertStringContainsString($path, app(PublicSitemapService::class)->xml('sitemap-jobs.xml'));
        $job->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(404, $seo->describe($path)['status']);
        $this->assertStringNotContainsString($path, app(PublicSitemapService::class)->xml('sitemap-jobs.xml'));
        $job->update(['expires_at' => now()->addDay(), 'title' => 'Demo cabinet maker']);
        $this->assertSame(404, $seo->describe($path)['status']);
        $job->update(['title' => 'Cabinet maker', 'slug' => 'ux-designer-c123']);
        $this->assertNull(collect($seo->describe('/jobs/ux-designer-c123')['schemas'])->firstWhere('@type', 'JobPosting'));
    }

    public function test_sold_property_is_removed_from_html_and_sitemap(): void
    {
        $row = \App\Models\Property::withoutEvents(fn () => \App\Models\Property::forceCreate([
            'user_id' => \App\Models\User::value('user_id'), 'title' => 'York riverside house',
            'category' => 'buy', 'property_type' => 'residential', 'country' => 'United Kingdom', 'city' => 'York',
            'price' => 200000, 'currency' => 'GBP', 'description' => 'A house with a garden.',
            'cover_image' => 'https://images.unsplash.com/photo-1564013799919-ab600027ffc6',
            'seller_name' => 'Seller', 'seller_phone' => '123', 'seller_email' => 'seller@example.test',
            'slug' => 'york-house-'.Str::random(12), 'active' => 1, 'approved' => 1,
        ]));
        $seo = app(PublicSeoService::class);
        $path = $seo->listingPath('property', $row);
        $this->assertSame(200, $seo->describe($path)['status']);
        $this->assertStringContainsString(e($row->title), $seo->describe('/property/category/residential')['content']);
        $row->forceFill(['sold_at' => now(), 'sale_status' => 'sold'])->save();
        $this->assertSame(404, $seo->describe($path)['status']);
        $this->assertStringNotContainsString($path, app(PublicSitemapService::class)->xml('sitemap-property.xml'));
    }

    public function test_non_home_html_drops_unverified_business_details_but_keeps_home_baseline(): void
    {
        $template = file_get_contents(base_path('../frontend/public/index.html'));
        $renderer = app(PublicSeoRenderer::class);
        $html = $renderer->render($template, app(PublicSeoService::class)->describe('/books'));
        preg_match_all('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $matches);
        foreach ($matches[1] as $json) {
            $this->assertNotContains(json_decode($json, true)['@type'], ['Organization', 'LocalBusiness']);
        }
        $this->assertCount(2, $renderer->baseline($template)['businessSchemas']);
    }

    public function test_book_and_service_public_detail_apis_reject_expired_or_pending_ads(): void
    {
        $book = \App\Models\Book::forceCreate([
            'user_id' => \App\Models\User::value('user_id'), 'title' => 'Woodworking handbook',
            'slug' => 'woodworking-'.Str::random(12), 'description' => 'A practical guide to woodworking.',
            'price' => 12, 'currency' => 'GBP', 'book_type' => 'non-fiction', 'content_kind' => 'book',
            'genre' => 'Non-Fiction', 'author_name' => 'Alex', 'country' => 'GB', 'language' => 'en',
            'format' => 'paperback', 'status' => 'active', 'expires_at' => now()->addDay(),
            'cover_image' => 'https://images.unsplash.com/photo-1544947950-fa07a98d237f',
        ]);
        $seo = app(PublicSeoService::class);
        $path = $seo->listingPath('books', $book);
        $this->assertStringContainsString(e($book->title), $seo->describe('/books/category/non-fiction')['content']);
        $this->assertNotNull(collect($seo->describe($path)['schemas'])->firstWhere('@type', 'Product'));
        $book->update(['expires_at' => now()->subSecond()]);
        $this->getJson('/api/v1/books-adverts/'.$book->slug)->assertNotFound();
        $this->assertSame(404, $seo->describe($path)['status']);
        $service = \App\Models\Service::forceCreate([
            'user_id' => \App\Models\Customer::value('customer_id'), 'category_id' => \App\Models\ServiceCategory::value('id'),
            'title' => 'Cabinet repairs', 'slug' => 'cabinet-repairs-'.Str::random(12), 'description' => 'Repair a cabinet.',
            'starting_price' => 25, 'country' => 'United Kingdom', 'status' => 'draft',
        ]);
        $this->getJson('/api/v1/services/'.$service->id)->assertNotFound();
        $this->assertSame(404, $seo->describe('/services/'.$service->slug)['status']);
    }

    public function test_advert_only_books_are_noindex_and_left_out_of_the_sitemap(): void
    {
        $make = fn (string $soldBy, string $kind) => \App\Models\Book::forceCreate([
            'user_id' => \App\Models\User::value('user_id'), 'title' => 'Handbook '.Str::random(6).' '.($soldBy === 'wwa' ? 'own' : 'external'),
            'slug' => 'handbook-'.$soldBy.'-'.Str::random(12), 'description' => 'A practical handbook.',
            'price' => 5, 'currency' => 'GBP', 'book_type' => 'non-fiction', 'content_kind' => $kind,
            'genre' => 'Non-Fiction', 'author_name' => 'Alex', 'country' => 'GB', 'language' => 'en',
            'format' => 'ebook', 'status' => 'active', 'expires_at' => now()->addDay(), 'sold_by' => $soldBy,
        ]);
        $own = $make('wwa', 'book');
        $thin = $make('advert', 'advert');
        $seo = app(PublicSeoService::class);

        $this->assertSame('index, follow', $seo->describe($seo->listingPath('books', $own))['robots']);
        $thinPage = $seo->describe($seo->listingPath('books', $thin));
        $this->assertSame(200, $thinPage['status']);
        $this->assertSame('noindex, follow', $thinPage['robots']);

        $xml = app(PublicSitemapService::class)->xml('sitemap-books.xml');
        $this->assertStringContainsString($own->slug, $xml);
        $this->assertStringNotContainsString($thin->slug, $xml);
    }

    public function test_non_home_fonts_are_non_blocking_with_a_no_script_fallback(): void
    {
        $renderer = app(PublicSeoRenderer::class);
        $template = file_get_contents(base_path('../frontend/public/index.html'));
        $html = $renderer->render($template, app(PublicSeoService::class)->describe('/books'), base_path('../frontend/public'));
        $this->assertStringContainsString('rel="preload" as="style"', $html);
        $this->assertStringContainsString('<noscript>', $html);
        $this->assertStringContainsString('data-public-cookie-style', $html);
        $this->assertSame($template, $renderer->render($template, app(PublicSeoService::class)->describe('/'), base_path('../frontend/public')));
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
