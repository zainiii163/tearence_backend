<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PlatformActivityEvent;
use App\Models\User;
use App\Services\LoginAuditService;
use App\Services\Platform\PlatformActivityLogger;
use App\Services\Platform\PlatformAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AnalyticsCorrectionsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertContains(DB::connection()->getDatabaseName(), ['wwa_qa_w1', 'wwa_qa_test'], 'Isolated QA database required');
    }

    private function customer(array $extra = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10), 'first_name' => 'W76', 'last_name' => 'Corrections',
            'email' => Str::uuid().'@example.test', 'password_hash' => bcrypt(Str::random(24)),
            'email_verified_at' => now(),
        ], $extra));
    }

    private function headers($actor): array
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($actor)];
    }

    public function test_response_errors_and_arbitrary_metadata_never_enter_the_ledger(): void
    {
        Route::middleware('api')->post('/api/v1/w76-privacy', fn () => response()->json([
            'message' => 'password=hunter otp=123456 token=private-secret person@example.test',
        ], 422));
        $this->postJson('/api/v1/w76-privacy', [
            'password' => 'secret-password', 'note' => 'personal payload',
        ])->assertStatus(422);
        $row = PlatformActivityEvent::latest('id')->firstOrFail();
        $this->assertSame('Validation failed', $row->error_summary);
        $this->assertSame('http_422', $row->error_code);
        $this->assertStringNotContainsString('private-secret', $row->toJson());

        $row = app(PlatformActivityLogger::class)->record('privacy_probe', [
            'http_status' => 500, 'error_summary' => 'personal payload',
            'error_code' => 'secret-password',
            'metadata' => ['note' => 'personal payload', 'password' => 'secret-password',
                'otp' => '123456', 'endpoint' => 'person@example.test', 'result_count' => 2],
        ]);
        $this->assertSame('Service error', $row->error_summary);
        $this->assertSame(['result_count' => 2], $row->metadata);
    }

    public function test_suggestions_and_admin_search_do_not_increment_public_searches(): void
    {
        $before = PlatformActivityEvent::where('event_type', 'search')->count();
        $this->getJson('/api/v1/search/suggestions?q=w76')->assertOk();
        $super = $this->customer(['is_super_admin' => true]);
        $this->getJson('/api/v1/admin/platform/customers/search?q=w76', $this->headers($super))->assertOk();
        $this->assertSame($before, PlatformActivityEvent::where('event_type', 'search')->count());
    }

    public function test_real_services_search_returns_200_and_logs_one_submission_without_query_text(): void
    {
        // Real endpoint + real Service model/query; this was the W7.4 HTTP 500.
        $before = PlatformActivityEvent::where('event_type', 'search')->count();
        $this->getJson('/api/v1/search/services?query=private-text')->assertOk();
        $row = PlatformActivityEvent::where('event_type', 'search')->latest('id')->firstOrFail();
        $this->assertSame('submitted', $row->metadata['search_kind']);
        $this->assertSame(hash('sha256', 'private-text'), $row->metadata['query_hash']);
        $this->assertSame(mb_strlen('private-text'), $row->metadata['query_length']);
        $this->assertStringNotContainsString('private-text', $row->toJson());
        // Page 2 is pagination, not another submitted search.
        $this->getJson('/api/v1/search/services?query=private-text&pagination[page]=2')->assertOk();
        $this->assertSame($before + 1, PlatformActivityEvent::where('event_type', 'search')->count());
    }

    public function test_range_wide_active_customer_count_excludes_admin_identity_and_admin_actions(): void
    {
        $customer = $this->customer();
        foreach ([
            ['customer', $customer->customer_id, 'posting_activity', 'web', '2019-01-01'],
            ['customer', $customer->customer_id, 'posting_activity', 'web', '2019-01-02'],
            ['user', $customer->customer_id, 'login', 'admin', '2019-01-01'],
            ['customer', $customer->customer_id + 1, 'admin_access', 'admin', '2019-01-01'],
        ] as [$type, $id, $event, $source, $date]) {
            PlatformActivityEvent::create(['event_id' => (string) Str::uuid(), 'event_type' => $event,
                'category' => 'accounts', 'actor_type' => $type, 'actor_id' => $id,
                'platform' => 'website', 'source' => $source, 'created_at' => $date.' 12:00:00']);
        }
        $service = new PlatformAnalyticsService;
        $summary = $service->summary($service->resolveRange('custom', '2019-01-01', '2019-01-02'), 'accounts');
        $metric = collect($summary['metrics'])->firstWhere('key', 'active_users');
        $this->assertSame(1, $metric['value']);
        $this->assertSame([1, 1], array_column($metric['daily'], 'value'));
    }

    public function test_mirrored_login_is_idempotent_and_timeline_reads_it_once(): void
    {
        $customer = $this->customer();
        $log = app(LoginAuditService::class)->recordCustomerSuccess($customer->email, $customer->customer_id);
        app(PlatformActivityLogger::class)->recordLogin($log);
        $this->assertSame(1, PlatformActivityEvent::where('login_log_id', $log->id)->count());
        $super = $this->customer(['is_super_admin' => true]);
        $response = $this->getJson("/api/v1/admin/platform/customers/{$customer->customer_id}/timeline?event_type=login",
            $this->headers($super))->assertOk();
        $response->assertJsonPath('data.pagination.total', 1);
    }

    public function test_timeline_filters_before_pagination_beyond_old_1000_row_cap(): void
    {
        $customer = $this->customer();
        $rows = [];
        for ($i = 0; $i < 1025; $i++) {
            $rows[] = ['event_id' => (string) Str::uuid(), 'event_type' => $i < 25 ? 'target_event' : 'other_event',
                'actor_type' => 'customer', 'actor_id' => $customer->customer_id, 'category' => 'content',
                'platform' => 'website', 'http_status' => $i < 25 ? 422 : 200,
                'created_at' => '2019-01-'.($i < 25 ? '01' : '02').' 12:00:00'];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('platform_activity_events')->insert($chunk);
        }
        $super = $this->customer(['is_super_admin' => true]);
        $url = "/api/v1/admin/platform/customers/{$customer->customer_id}/timeline?event_type=target_event&per_page=10&from=2019-01-01&to=2019-01-02";
        $first = $this->getJson($url.'&page=1', $this->headers($super))->assertOk();
        $third = $this->getJson($url.'&page=3', $this->headers($super))->assertOk();
        $third->assertJsonPath('data.pagination.total', 25)->assertJsonPath('data.failed_operations_count', 25);
        $this->assertCount(5, $third->json('data.items'));
        $this->assertEmpty(array_intersect(array_column($first->json('data.items'), 'id'), array_column($third->json('data.items'), 'id')));
    }

    public function test_traffic_platform_is_validated_defaults_to_website_and_reports_app(): void
    {
        $payload = ['event_id' => (string) Str::uuid(), 'session_id' => 'w76-session', 'path' => '/jobs/w76'];
        $headers = ['User-Agent' => 'WWA Mobile Android'];
        $this->postJson('/api/v1/traffic/track', $payload, $headers)->assertStatus(202);
        $this->assertDatabaseHas('traffic_events', ['event_id' => $payload['event_id'], 'platform' => 'website']);
        $payload['event_id'] = (string) Str::uuid();
        $payload['platform'] = 'app';
        $this->postJson('/api/v1/traffic/track', $payload, $headers)->assertStatus(202);
        $this->postJson('/api/v1/traffic/track', $payload, $headers)->assertStatus(202);
        $this->assertSame(1, DB::table('traffic_events')->where('event_id', $payload['event_id'])->count());
        $this->assertDatabaseHas('traffic_events', ['event_id' => $payload['event_id'], 'platform' => 'app']);
        $payload['platform'] = 'robot';
        $this->postJson('/api/v1/traffic/track', $payload, $headers)->assertStatus(422);
        $this->getJson('/api/v1/search/suggestions?q=w76', ['X-Analytics-Platform' => 'robot'])->assertStatus(422);
    }

    public function test_payment_buckets_use_status_and_ignore_mock_crypto(): void
    {
        $at = '2018-05-05 12:00:00';
        $member = User::forceCreate([
            'user_uid' => Str::random(13), 'first_name' => 'W76', 'last_name' => 'Payer',
            'email' => Str::uuid().'@example.test', 'password' => bcrypt(Str::random(24)),
        ]);
        $bookId = DB::table('books_adverts')->insertGetId([
            'title' => 'W76 payments', 'slug' => 'w76-payments-'.Str::random(8),
            'description' => 'd', 'book_type' => 'non-fiction', 'author_name' => 'QA',
            'language' => 'en', 'format' => 'ebook', 'price' => 0, 'country' => 'GB',
            'user_id' => $member->user_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $planId = DB::table('pricing_plans')->insertGetId([
            'name' => 'W76 plan', 'price' => 10, 'features' => '[]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['completed', 'pending', 'failed', 'refunded'] as $status) {
            DB::table('book_payments')->insert([
                'book_id' => $bookId, 'user_id' => $member->user_id, 'plan_id' => $planId, 'amount' => 10,
                'status' => $status, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        foreach ([[false, 'finished'], [true, 'finished'], [false, 'waiting'], [false, 'failed'], [false, 'refunded'], [false, 'on_hold'], [true, 'on_hold']] as [$mock, $status]) {
            DB::table('crypto_payments')->insert([
                'ledger_id' => 'w76-'.Str::uuid(), 'amount' => 1, 'status' => $status,
                'mock' => $mock, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $super = $this->customer(['is_super_admin' => true]);
        $response = $this->getJson('/api/v1/admin/platform/analytics?range=custom&from=2018-05-05&to=2018-05-05&category=payments', $this->headers($super))
            ->assertOk();
        $metrics = collect($response->json('data.metrics'))->keyBy('key');
        $this->assertSame(2, $metrics['payments']['value']);
        $this->assertSame(2, $metrics['payments_pending']['value']);
        $this->assertSame(2, $metrics['payments_failed']['value']);
        $this->assertSame(2, $metrics['payments_refunded']['value']);
        // Unknown real statuses are labelled, and mock rows are never counted.
        $this->assertSame(1, $metrics['payments_unclassified']['value']);
    }

    public function test_activity_attribution_header_is_validated_and_recorded(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'], ['X-Analytics-Platform' => 'app'])
            ->assertStatus(422);
        $this->assertDatabaseHas('platform_activity_events', [
            'event_type' => 'password_reset_attempt', 'platform' => 'app',
        ]);
    }

    public function test_other_advert_counters_are_reported_once_as_lifetime_totals(): void
    {
        $user = User::forceCreate([
            'user_uid' => Str::random(13), 'first_name' => 'W78', 'last_name' => 'Counter',
            'email' => Str::uuid().'@example.test', 'password' => bcrypt(Str::random(24)),
        ]);
        $bannerCategory = DB::table('banner_categories')->value('id')
            ?? DB::table('banner_categories')->insertGetId(['name' => 'W78', 'slug' => 'w78-'.Str::random(6)]);
        DB::table('banner_ads')->insert([
            'title' => 'W78 banner', 'slug' => 'w78-banner-'.Str::random(6), 'business_name' => 'W78',
            'email' => 'b@example.test', 'banner_size' => '728x90', 'banner_image' => 'x.jpg',
            'destination_link' => 'https://example.test', 'banner_category_id' => $bannerCategory,
            'country' => 'GB', 'views_count' => 5, 'clicks_count' => 2,
        ]);
        $vehicleCategory = DB::table('vehicle_categories')->value('id')
            ?? DB::table('vehicle_categories')->insertGetId(['name' => 'W78', 'slug' => 'w78-'.Str::random(6)]);
        $make = DB::table('vehicle_makes')->value('id')
            ?? DB::table('vehicle_makes')->insertGetId(['name' => 'W78', 'slug' => 'w78-'.Str::random(6)]);
        $model = DB::table('vehicle_models')->value('id')
            ?? DB::table('vehicle_models')->insertGetId(['make_id' => $make, 'name' => 'W78', 'slug' => 'w78-'.Str::random(6)]);
        DB::table('vehicles')->insert([
            'category_id' => $vehicleCategory, 'make_id' => $make, 'model_id' => $model,
            'title' => 'W78 vehicle', 'year' => 2025, 'country' => 'GB', 'city' => 'London',
            'views' => 7, 'clicks' => 3, 'user_id' => $user->user_id,
        ]);
        DB::table('books')->insert([
            'title' => 'W78 book', 'slug' => 'w78-book-'.Str::random(6), 'description' => 'd',
            'price' => 0, 'book_type' => 'non-fiction', 'author_name' => 'W78', 'country' => 'GB',
            'language' => 'en', 'format' => 'ebook', 'user_id' => $user->user_id, 'views_count' => 4,
        ]);
        DB::table('sponsored_adverts')->insert([
            'title' => 'W78 sponsored', 'description' => 'd', 'advert_type' => 'standard',
            'country' => 'GB', 'city' => 'London', 'seller_name' => 'W78', 'phone' => '1',
            'email' => 's@example.test', 'sponsorship_price' => 1, 'slug' => 'w78-sp-'.Str::random(6),
            'views_count' => 6,
        ]);
        DB::table('promoted_adverts')->insert([
            'title' => 'W78 promoted', 'slug' => 'w78-pr-'.Str::random(6), 'description' => 'd',
            'advert_type' => 'standard', 'country' => 'GB', 'main_image' => 'x.jpg',
            'seller_name' => 'W78', 'phone' => '1', 'email' => 'p@example.test',
            'views_count' => 8, 'clicks_count' => 2,
        ]);

        $super = $this->customer(['is_super_admin' => true]);
        $response = $this->getJson('/api/v1/admin/platform/analytics?range=7d', $this->headers($super))->assertOk();
        $counters = collect($response->json('data.lifetime_counters'))->keyBy('key');
        foreach (['banner_views' => 5, 'banner_clicks' => 2, 'vehicle_views' => 7, 'vehicle_clicks' => 3,
            'book_views' => 4, 'sponsored_views' => 6,
            'promoted_views' => 8, 'promoted_clicks' => 2] as $key => $value) {
            $this->assertSame($value, $counters[$key]['value'], $key);
            $this->assertFalse($counters[$key]['range_applicable']);
        }
        // The sponsored click column does not exist: labelled, not reported as 0.
        $this->assertFalse($counters['sponsored_clicks']['supported']);
        $this->assertStringContainsString('not available', $counters['sponsored_clicks']['reason']);
        $rangeMetric = collect($response->json('data.metrics'))->firstWhere('key', 'other_advert_range');
        $this->assertFalse($rangeMetric['supported']);
        $this->assertStringContainsString('lifetime counters', $rangeMetric['reason']);
    }

    public function test_cross_guard_identity_confusion_is_rejected_by_provider_binding(): void
    {
        $customer = $this->customer(['is_super_admin' => true]);
        $valid = JWTAuth::fromUser($customer);
        $this->assertSame(sha1(\App\Models\Customer::class), app('tymon.jwt')->setToken($valid)->getPayload()->get('prv'));
        $this->getJson('/api/v1/admin/platform/analytics', ['Authorization' => 'Bearer '.$valid])->assertOk();

        foreach ([sha1(\App\Models\User::class), null] as $forgedBinding) {
            $this->app['auth']->forgetGuards();
            $this->app->forgetInstance('tymon.jwt.auth');
            $this->app->forgetInstance('tymon.jwt');
            $token = JWTAuth::claims(['prv' => $forgedBinding])->fromUser($customer);
            $this->getJson('/api/v1/admin/platform/analytics', ['Authorization' => 'Bearer '.$token])
                ->assertStatus(401);
        }
    }

    public function test_every_allowlisted_public_search_logs_once_and_excludes_pagination(): void
    {
        $endpoints = [
            '/api/v1/search/services' => 'query',
            '/api/v1/search/listings' => 'q',
            '/api/v1/affiliates/search' => 'q',
            '/api/v1/authors/search' => 'q',
            '/api/v1/featured-adverts/search' => 'q',
            '/api/v1/services-solutions/search' => 'search',
            '/api/v1/buysell/search' => 'search',
            '/api/v1/services' => 'search',
        ];
        foreach ($endpoints as $path => $key) {
            $before = PlatformActivityEvent::where('event_type', 'search')->count();
            $this->getJson($path.'?'.$key.'=w77term')->assertOk();
            $this->assertSame($before + 1, PlatformActivityEvent::where('event_type', 'search')->count(), $path);
            $this->getJson($path.'?'.$key.'=w77term&page=2')->assertOk();
            $this->assertSame($before + 1, PlatformActivityEvent::where('event_type', 'search')->count(), $path.' page 2');
            $row = PlatformActivityEvent::where('event_type', 'search')->latest('id')->firstOrFail();
            $this->assertSame(hash('sha256', 'w77term'), $row->metadata['query_hash']);
            $this->assertStringNotContainsString('w77term', $row->toJson());
        }
    }

    public function test_impression_endpoint_deduplicates_and_feeds_the_metric(): void
    {
        $customer = $this->customer();
        $listingId = DB::table('listing')->insertGetId([
            'customer_id' => $customer->customer_id, 'title' => 'W77 impression',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = ['listing_id' => $listingId, 'event_type' => 'impression'];
        $this->postJson('/api/v1/analytics/track-event', $payload, $this->headers($customer))->assertCreated();
        $this->postJson('/api/v1/analytics/track-event', $payload, $this->headers($customer))->assertOk();
        $this->assertSame(1, DB::table('listing_analytics')
            ->where('listing_id', $listingId)->where('event_type', 'impression')->count());

        $super = $this->customer(['is_super_admin' => true]);
        $response = $this->getJson('/api/v1/admin/platform/analytics?range=today&category=adverts', $this->headers($super))->assertOk();
        $metric = collect($response->json('data.metrics'))->firstWhere('key', 'advert_impressions');
        $this->assertSame(1, $metric['value']);
    }

    public function test_real_advert_tracking_endpoint_writes_view_and_click_rows(): void
    {
        $customer = $this->customer();
        $listingId = DB::table('listing')->insertGetId([
            'customer_id' => $customer->customer_id, 'title' => 'W76 listing',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson('/api/v1/analytics/track-event', ['listing_id' => $listingId, 'event_type' => 'view'], $this->headers($customer))
            ->assertCreated();
        $this->postJson('/api/v1/analytics/track-event', ['listing_id' => $listingId, 'event_type' => 'click'], $this->headers($customer))
            ->assertCreated();

        $this->assertDatabaseHas('listing_analytics', ['listing_id' => $listingId, 'event_type' => 'view']);
        $this->assertDatabaseHas('listing_analytics', ['listing_id' => $listingId, 'event_type' => 'click']);
        // Unsupported event types are still rejected.
        $this->postJson('/api/v1/analytics/track-event', ['listing_id' => $listingId, 'event_type' => 'purchase'], $this->headers($customer))
            ->assertStatus(400);
    }
}
