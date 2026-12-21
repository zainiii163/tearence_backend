<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PlatformActivityEvent;
use App\Models\TrafficEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Aggregation is database-backed and unsupported metrics are never invented. */
class PlatformAnalyticsMetricsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        PlatformActivityEvent::query()->delete();
        TrafficEvent::query()->delete();
        Cache::flush();
    }

    private function customer(array $extra = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Metric',
            'last_name' => 'User',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ], $extra));
    }

    private function auth(Customer $customer): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($customer)];
    }

    private function pageview(Carbon $at, string $session, string $visitor): TrafficEvent
    {
        return TrafficEvent::create([
            'event_id' => (string) Str::uuid(),
            'session_id' => $session,
            'visitor_hash' => $visitor,
            'path' => '/qa/'.Str::random(6),
            'category' => 'other',
            'device_type' => 'desktop',
            'browser' => 'Chrome',
            'created_at' => $at,
        ]);
    }

    private function activity(array $extra = []): PlatformActivityEvent
    {
        return PlatformActivityEvent::create(array_merge([
            'event_id' => (string) Str::uuid(),
            'event_type' => 'qa_feed',
            'category' => 'accounts',
            'actor_type' => 'customer',
            'actor_email' => 'person@example.test',
            'platform' => 'website',
            'created_at' => Carbon::now(),
        ], $extra));
    }

    private function metrics($response): array
    {
        return collect($response->json('data.metrics'))->keyBy('key')->all();
    }

    public function test_summary_uses_real_records_and_marks_unsupported_metrics(): void
    {
        $super = $this->customer(['is_super_admin' => true]);

        $this->pageview(Carbon::now(), 's1', str_repeat('a', 64));
        $this->pageview(Carbon::now(), 's2', str_repeat('b', 64));
        $this->pageview(Carbon::now()->subDays(40), 's3', str_repeat('c', 64));
        $this->activity(['actor_id' => $super->customer_id]);

        $response = $this->getJson('/api/v1/admin/platform/analytics?range=7d', $this->auth($super))->assertOk();
        $metrics = $this->metrics($response);

        $this->assertSame(2, $metrics['pageviews']['value'], 'old pageview leaked into 7d');
        $this->assertSame(2, $metrics['sessions']['value']);
        $this->assertSame(1, $metrics['active_users']['value']);
        $this->assertTrue($metrics['searches']['supported']);
        $this->assertSame(0, $metrics['searches']['value']);
        $this->assertGreaterThanOrEqual(1, $metrics['registrations']['value']);

        $this->assertTrue(
            PlatformActivityEvent::where('event_type', 'admin_access')
                ->where('actor_id', $super->customer_id)
                ->exists(),
            'admin access was not audited'
        );
    }

    public function test_post_metric_counts_real_rows_per_category(): void
    {
        $super = $this->customer(['is_super_admin' => true]);
        $employer = User::forceCreate([
            'user_uid' => Str::random(13),
            'first_name' => 'QA',
            'last_name' => 'Employer',
            'email' => Str::random(8).'@example.test',
            'password' => bcrypt('secret'),
        ]);

        $member = $this->customer();
        $listingId = DB::table('listing')->insertGetId([
            'customer_id' => $member->customer_id,
            'title' => 'QA Listing',
            'created_at' => '2020-01-15 10:00:00',
            'updated_at' => '2020-01-15 10:00:00',
        ]);
        foreach (['view', 'click'] as $eventType) {
            DB::table('listing_analytics')->insert([
                'listing_id' => $listingId,
                'customer_id' => null,
                'event_type' => $eventType,
                'event_date' => '2020-01-15 10:00:00',
                'created_at' => '2020-01-15 10:00:00',
                'updated_at' => '2020-01-15 10:00:00',
            ]);
        }

        DB::table('jobs')->insert([
            'user_id' => $employer->user_id,
            'title' => 'QA Vacancy',
            'slug' => 'qa-vacancy-'.Str::random(6),
            'description' => 'QA',
            'company_name' => 'QA Ltd',
            'country' => 'UK',
            'city' => 'London',
            'work_type' => 'full_time',
            'experience_level' => 'mid',
            'application_method' => 'email',
            'application_email' => 'qa@example.test',
            'created_at' => '2020-01-15 10:00:00',
            'updated_at' => '2020-01-15 10:00:00',
        ]);

        $response = $this->getJson(
            '/api/v1/admin/platform/analytics?range=custom&from=2020-01-15&to=2020-01-15',
            $this->auth($super)
        )->assertOk();

        $metrics = $this->metrics($response);
        $this->assertSame(1, $metrics['posts']['value']);

        $jobs = collect($response->json('data.categories'))->firstWhere('category', 'jobs');
        $this->assertNotNull($jobs);
        $this->assertSame(1, $jobs['value']);
        $this->assertCount(1, $jobs['daily']);

        $this->assertSame(1, $metrics['advert_views']['value']);
        $this->assertSame(1, $metrics['advert_clicks']['value']);
    }

    public function test_search_metric_counts_search_events(): void
    {
        $super = $this->customer(['is_super_admin' => true]);
        $this->activity(['event_type' => 'search', 'category' => 'content', 'metadata' => ['search_kind' => 'submitted']]);

        $response = $this->getJson('/api/v1/admin/platform/analytics?range=7d', $this->auth($super))->assertOk();
        $metrics = $this->metrics($response);

        $this->assertTrue($metrics['searches']['supported']);
        $this->assertSame(1, $metrics['searches']['value']);
    }

    public function test_metric_values_match_database_counts(): void
    {
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/platform/analytics?range=30d', $this->auth($super))->assertOk();
        $metrics = $this->metrics($response);
        $from = Carbon::parse($response->json('data.range.from'))->startOfDay();
        $to = Carbon::parse($response->json('data.range.to'))->endOfDay();

        $sources = [
            'job_applications' => ['job_applications'],
            'enquiries' => ['property_enquiries', 'vehicle_enquiries', 'buy_sell_enquiries'],
            'bookings' => ['travel_bookings', 'venue_bookings'],
            'purchases' => ['store_orders', 'service_orders', 'book_purchases', 'buy_sell_purchases', 'template_purchases', 'business_tool_purchases', 'image_advert_purchases', 'banner_purchases', 'book_advert_purchases'],
        ];

        foreach ($sources as $metric => $tables) {
            $expected = 0;
            foreach ($tables as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'created_at')) {
                    $expected += DB::table($table)->whereBetween('created_at', [$from, $to])->count();
                }
            }

            $this->assertSame($expected, $metrics[$metric]['value'], $metric.' does not match its source tables');
        }
    }

    public function test_app_platform_supports_traffic_but_not_unattributed_business_tables(): void
    {
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/platform/analytics?range=7d&platform=app', $this->auth($super))->assertOk();
        $metrics = $this->metrics($response);

        $this->assertTrue($metrics['pageviews']['supported']);
        $this->assertFalse($metrics['posts']['supported']);
    }

    public function test_category_filter_returns_only_that_group(): void
    {
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/platform/analytics?range=7d&category=traffic', $this->auth($super))->assertOk();
        $metrics = collect($response->json('data.metrics'));

        $this->assertCount(2, $metrics);
        $this->assertSame(['traffic'], $metrics->pluck('category')->unique()->values()->all());
    }

    public function test_activity_feed_masks_identity_and_filters(): void
    {
        $super = $this->customer(['is_super_admin' => true]);
        $this->activity(['event_type' => 'qa_feed', 'actor_email' => 'person@example.test', 'platform' => 'website']);

        $response = $this->getJson(
            '/api/v1/admin/platform/analytics/activity?range=7d&platform=website&event_type=qa_feed',
            $this->auth($super)
        )->assertOk();

        $item = collect($response->json('data.items'))->firstWhere('event_type', 'qa_feed');
        $this->assertNotNull($item);
        $this->assertSame('p***@example.test', $item['actor_email']);
    }
}
