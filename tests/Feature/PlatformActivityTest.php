<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PlatformActivityEvent;
use App\Services\Platform\PlatformActivityLogger;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Stevebauman\Location\Facades\Location;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Activity persistence, de-duplication, redaction and retention. */
class PlatformActivityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        PlatformActivityEvent::query()->delete();
    }

    private function event(array $extra = []): PlatformActivityEvent
    {
        return PlatformActivityEvent::create(array_merge([
            'event_id' => (string) Str::uuid(),
            'event_type' => 'qa_event',
            'category' => 'other',
            'actor_type' => 'guest',
            'platform' => 'website',
            'created_at' => Carbon::now(),
        ], $extra));
    }

    public function test_failed_request_is_recorded_once_with_correlation_id(): void
    {
        $correlationId = 'qa-'.Str::uuid();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'], [
            'X-Correlation-ID' => $correlationId,
        ])->assertStatus(422)->assertHeader('X-Correlation-ID', $correlationId);

        $rows = PlatformActivityEvent::where('correlation_id', $correlationId)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('password_reset_attempt', $rows->first()->event_type);
        $this->assertSame(422, $rows->first()->http_status);
        $this->assertSame('guest', $rows->first()->actor_type);
    }

    public function test_metadata_redacts_secrets(): void
    {
        app(PlatformActivityLogger::class)->record('qa_secret_test', [
            'metadata' => [
                'password' => 'super-secret',
                'otp' => '123456',
                'token' => 'abc123',
                'card_number' => '4111111111111111',
                'note' => 'visible',
            ],
        ]);

        $row = PlatformActivityEvent::where('event_type', 'qa_secret_test')->firstOrFail();

        $this->assertSame([], $row->metadata);
    }

    public function test_activity_table_has_no_raw_network_identifiers(): void
    {
        foreach (['ip_address', 'user_agent', 'password', 'token'] as $column) {
            $this->assertFalse(Schema::hasColumn('platform_activity_events', $column), $column);
        }
    }

    public function test_login_failure_is_mirrored_without_secrets(): void
    {
        $email = 'qa-login-'.Str::random(6).'@example.test';
        Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'QA',
            'last_name' => 'Login',
            'email' => $email,
            'password_hash' => bcrypt('correct-password'),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'wrong-password',
        ])->assertStatus(401);

        $row = PlatformActivityEvent::where('actor_email', $email)->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame('login_failed', $row->event_type);
        $this->assertSame(401, $row->http_status);
        $this->assertNull($row->metadata['password'] ?? null);
    }

    public function test_successful_signup_is_recorded(): void
    {
        $email = 'qa-signup-'.Str::random(6).'@example.test';

        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'QA',
            'last_name' => 'Signup',
            'email' => $email,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'user_type' => 'basic',
        ]);

        $this->assertLessThan(400, $response->status(), 'signup failed: '.$response->getContent());

        $row = PlatformActivityEvent::where('actor_email', $email)->where('event_type', 'signup')->first();
        $this->assertNotNull($row);
        $this->assertSame($response->status(), $row->http_status);
        $this->assertNotNull($row->created_at);
    }

    public function test_failed_verification_attempt_is_recorded(): void
    {
        $correlationId = 'qa-'.Str::uuid();

        $this->postJson('/api/v1/auth/verify-email', [
            'email' => 'qa-none-'.Str::random(5).'@example.test',
            'code' => '000000',
        ], ['X-Correlation-ID' => $correlationId]);

        $row = PlatformActivityEvent::where('correlation_id', $correlationId)->first();
        $this->assertNotNull($row);
        $this->assertSame('verification_failed', $row->event_type);
        $this->assertGreaterThanOrEqual(400, (int) $row->http_status);
    }

    public function test_successful_login_is_mirrored(): void
    {
        $email = 'qa-success-'.Str::random(6).'@example.test';
        Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'QA',
            'last_name' => 'Login',
            'email' => $email,
            'password_hash' => bcrypt('CorrectPass123'),
            'email_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'CorrectPass123',
        ])->assertOk();

        $row = PlatformActivityEvent::where('actor_email', $email)->where('event_type', 'login')->first();
        $this->assertNotNull($row);
        $this->assertSame(200, $row->http_status);
    }

    private function authHeaders(Customer $customer): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($customer)];
    }

    public function test_posting_mutation_is_recorded_with_actor(): void
    {
        $customer = Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'QA',
            'last_name' => 'Poster',
            'email' => 'qa-poster-'.Str::random(6).'@example.test',
            'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/business', [], $this->authHeaders($customer));

        $row = PlatformActivityEvent::where('event_type', 'posting_activity')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($customer->customer_id, $row->actor_id);
        $this->assertNotNull($row->http_status);
    }

    public function test_suggestions_are_not_submitted_searches(): void
    {
        $term = 'private-search-'.Str::random(5);

        $this->getJson('/api/v1/search/suggestions?q='.urlencode($term))->assertOk();

        $this->assertSame(0, PlatformActivityEvent::where('event_type', 'search')->count());
    }

    public function test_approximate_location_resolution_uses_geolocation_service(): void
    {
        $ip = '203.0.113.'.random_int(10, 250);
        Location::swap(new class
        {
            public function get($ip)
            {
                return (object) ['countryName' => 'Testland', 'cityName' => 'Testville'];
            }
        });

        $resolved = \App\Support\RequestFingerprint::location($ip);

        $this->assertSame('Testland', $resolved['country']);
        $this->assertSame('Testville', $resolved['city']);
        // Only a keyed hash of the IP is ever stored.
        $this->assertSame(hash_hmac('sha256', $ip, (string) config('app.key')), \App\Support\RequestFingerprint::ipHash($ip));
    }

    public function test_forwarded_client_ip_is_only_trusted_from_configured_proxies(): void
    {
        $trusted = \Illuminate\Http\Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
        ]);
        $trusted->setTrustedProxies(['10.0.0.5'], \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
        $this->assertSame('203.0.113.10', $trusted->ip());

        $untrusted = \Illuminate\Http\Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.6',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
        ]);
        $untrusted->setTrustedProxies(['10.0.0.5'], \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
        $this->assertSame('10.0.0.6', $untrusted->ip());
    }

    public function test_analytics_failure_does_not_break_login(): void
    {
        $email = 'qa-resilient-'.Str::random(6).'@example.test';
        Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'QA',
            'last_name' => 'Resilient',
            'email' => $email,
            'password_hash' => bcrypt('CorrectPass123'),
            'email_verified_at' => now(),
        ]);

        $this->mock(PlatformActivityLogger::class, function ($mock) {
            $mock->shouldReceive('recordLogin')->andThrow(new \RuntimeException('analytics down'));
            $mock->shouldReceive('record')->andReturn(null);
        });

        $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'CorrectPass123',
        ])->assertOk();
    }

    public function test_retention_prune_deletes_old_events_only(): void
    {
        $old = $this->event(['created_at' => Carbon::now()->subDays(200)]);
        $recent = $this->event(['created_at' => Carbon::now()->subDays(3)]);

        $this->artisan('platform:prune-activity --days=180')->assertExitCode(0);

        $this->assertNull(PlatformActivityEvent::find($old->id));
        $this->assertNotNull(PlatformActivityEvent::find($recent->id));
    }
}
