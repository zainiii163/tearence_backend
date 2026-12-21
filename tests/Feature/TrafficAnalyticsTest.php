<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\TrafficEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** First-party traffic: collection, de-duplication, filters, authorization and retention. */
class TrafficAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Deterministic aggregation; rolled back with the surrounding transaction.
        TrafficEvent::query()->delete();
    }

    private function customer(array $extra = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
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

    private function chrome(): string
    {
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'event_id' => (string) Str::uuid(),
            'session_id' => 'sess-'.Str::random(16),
            'path' => '/jobs/qa-vacancy',
        ], $extra);
    }

    private function event(array $extra = []): TrafficEvent
    {
        return TrafficEvent::create(array_merge([
            'event_id' => (string) Str::uuid(),
            'session_id' => 'sess-'.Str::random(16),
            'visitor_hash' => hash('sha256', Str::random(20)),
            'path' => '/jobs/qa-vacancy',
            'category' => 'jobs',
            'referrer_host' => null,
            'device_type' => 'desktop',
            'browser' => 'Chrome',
            'created_at' => Carbon::now(),
        ], $extra));
    }

    public function test_public_tracking_stores_privacy_safe_event(): void
    {
        $this->postJson(
            '/api/v1/traffic/track',
            $this->payload(['referrer' => 'https://www.google.com/search?q=wwa']),
            ['User-Agent' => $this->chrome()]
        )->assertStatus(202)->assertJson(['status' => 'accepted']);

        $event = TrafficEvent::firstOrFail();
        $this->assertSame('/jobs/qa-vacancy', $event->path);
        $this->assertSame('jobs', $event->category);
        $this->assertSame('google.com', $event->referrer_host);
        $this->assertSame('Chrome', $event->browser);
        $this->assertSame('desktop', $event->device_type);
        $this->assertSame(64, strlen($event->visitor_hash));

        // No raw network identifiers are persisted.
        $this->assertFalse(Schema::hasColumn('traffic_events', 'ip_address'));
        $this->assertFalse(Schema::hasColumn('traffic_events', 'user_agent'));
    }

    public function test_homepage_is_categorised_as_home(): void
    {
        $this->postJson('/api/v1/traffic/track', $this->payload(['path' => '/']), [
            'User-Agent' => $this->chrome(),
        ])->assertStatus(202);

        $this->assertSame('home', TrafficEvent::firstOrFail()->category);
    }

    public function test_duplicate_event_id_is_ignored(): void
    {
        $payload = $this->payload();

        $this->postJson('/api/v1/traffic/track', $payload, ['User-Agent' => $this->chrome()])->assertStatus(202);
        $this->postJson('/api/v1/traffic/track', $payload, ['User-Agent' => $this->chrome()])->assertStatus(202);

        $this->assertSame(1, TrafficEvent::where('event_id', $payload['event_id'])->count());
    }

    public function test_bots_and_admin_paths_are_not_tracked(): void
    {
        $this->postJson('/api/v1/traffic/track', $this->payload(), [
            'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        ])->assertStatus(202);

        $this->postJson('/api/v1/traffic/track', $this->payload(['path' => '/admin/dashboard']), [
            'User-Agent' => $this->chrome(),
        ])->assertStatus(202);

        $this->assertSame(0, TrafficEvent::count());
    }

    public function test_invalid_tracking_payload_is_rejected(): void
    {
        $this->postJson('/api/v1/traffic/track', $this->payload(['path' => 'jobs']), [
            'User-Agent' => $this->chrome(),
        ])->assertStatus(422);

        $this->postJson('/api/v1/traffic/track', ['event_id' => 'short'], [
            'User-Agent' => $this->chrome(),
        ])->assertStatus(422);
    }

    private function seedRangeEvents(): void
    {
        $this->event(['session_id' => 'sess-today', 'visitor_hash' => str_repeat('a', 64), 'path' => '/jobs/a']);
        $this->event(['session_id' => 'sess-today', 'visitor_hash' => str_repeat('a', 64), 'path' => '/jobs/b']);
        $this->event(['created_at' => Carbon::now()->subDays(10), 'session_id' => 'sess-old', 'visitor_hash' => str_repeat('b', 64), 'path' => '/books/x', 'category' => 'books']);
        $this->event(['created_at' => Carbon::now()->subDays(40), 'session_id' => 'sess-older', 'visitor_hash' => str_repeat('c', 64)]);
    }

    public function test_seven_day_range_aggregates(): void
    {
        $this->seedRangeEvents();
        $superAdmin = $this->customer(['is_super_admin' => true]);

        $this->getJson('/api/v1/admin/traffic/summary?range=7d', $this->auth($superAdmin))
            ->assertOk()
            ->assertJsonPath('data.totals.pageviews', 2)
            ->assertJsonPath('data.totals.sessions', 1)
            ->assertJsonPath('data.totals.unique_visitors', 1)
            ->assertJsonCount(7, 'data.trend');
    }

    public function test_thirty_day_range_aggregates(): void
    {
        $this->seedRangeEvents();
        $superAdmin = $this->customer(['is_super_admin' => true]);

        $this->getJson('/api/v1/admin/traffic/summary?range=30d', $this->auth($superAdmin))
            ->assertOk()
            ->assertJsonPath('data.totals.pageviews', 3)
            ->assertJsonPath('data.totals.sessions', 2);
    }

    public function test_custom_range_aggregates(): void
    {
        $this->seedRangeEvents();
        $superAdmin = $this->customer(['is_super_admin' => true]);
        $from = Carbon::now()->subDays(45)->toDateString();
        $to = Carbon::now()->toDateString();

        $this->getJson("/api/v1/admin/traffic/summary?range=custom&from={$from}&to={$to}", $this->auth($superAdmin))
            ->assertOk()
            ->assertJsonPath('data.totals.pageviews', 4);
    }

    public function test_guest_cannot_read_traffic(): void
    {
        $this->getJson('/api/v1/admin/traffic/summary')->assertStatus(401);
    }

    public function test_admin_role_is_not_enough_for_traffic(): void
    {
        // An "admin" role is not enough: the check is explicitly is_super_admin.
        $adminRole = $this->customer(['role' => 'admin']);
        $this->getJson('/api/v1/admin/traffic/summary', $this->auth($adminRole))->assertStatus(403);
    }

    public function test_super_admin_can_read_traffic(): void
    {
        $superAdmin = $this->customer(['is_super_admin' => true]);
        $this->getJson('/api/v1/admin/traffic/summary', $this->auth($superAdmin))
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    private function seedBreakdownEvents(): void
    {
        $this->event(['path' => '/vehicles/a', 'category' => 'vehicles', 'referrer_host' => 'facebook.com', 'device_type' => 'mobile', 'browser' => 'Safari']);
        $this->event(['path' => '/vehicles/a', 'category' => 'vehicles', 'referrer_host' => 'facebook.com', 'device_type' => 'mobile', 'browser' => 'Safari']);
        $this->event(['path' => '/books/b', 'category' => 'books', 'referrer_host' => null]);
    }

    public function test_summary_breakdowns(): void
    {
        $this->seedBreakdownEvents();
        $superAdmin = $this->customer(['is_super_admin' => true]);

        $this->getJson('/api/v1/admin/traffic/summary?range=today', $this->auth($superAdmin))
            ->assertOk()
            ->assertJsonPath('data.referrers.0.referrer', 'facebook.com')
            ->assertJsonPath('data.devices.0.device', 'mobile')
            ->assertJsonPath('data.browsers.0.browser', 'Safari')
            ->assertJsonPath('data.categories.0.category', 'vehicles');
    }

    public function test_pages_endpoint(): void
    {
        $this->seedBreakdownEvents();
        $superAdmin = $this->customer(['is_super_admin' => true]);

        $this->getJson('/api/v1/admin/traffic/pages?range=today&limit=10', $this->auth($superAdmin))
            ->assertOk()
            ->assertJsonPath('data.items.0.path', '/vehicles/a')
            ->assertJsonPath('data.items.0.pageviews', 2);
    }

    public static function invalidRanges(): array
    {
        return [
            'missing dates' => ['range=custom'],
            'end before start' => ['range=custom&from='.Carbon::today()->toDateString().'&to='.Carbon::yesterday()->toDateString()],
            'too long' => ['range=custom&from='.Carbon::today()->subDays(400)->toDateString().'&to='.Carbon::today()->toDateString()],
        ];
    }

    /** @dataProvider invalidRanges */
    public function test_custom_range_is_validated(string $query): void
    {
        $superAdmin = $this->customer(['is_super_admin' => true]);
        $this->getJson('/api/v1/admin/traffic/summary?'.$query, $this->auth($superAdmin))->assertStatus(422);
    }

    public function test_prune_command_applies_retention_window(): void
    {
        $old = $this->event(['created_at' => Carbon::now()->subDays(100)]);
        $recent = $this->event(['created_at' => Carbon::now()->subDays(3)]);

        $this->artisan('traffic:prune --days=90')->assertExitCode(0);

        $this->assertNull(TrafficEvent::find($old->id));
        $this->assertNotNull(TrafficEvent::find($recent->id));
    }
}
