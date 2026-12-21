<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\LoginAuditService;
use App\Services\Platform\PlatformActivityLogger;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Customer search and activity timeline privacy/authorization. */
class CustomerTroubleshootingTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(array $extra = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Lookup',
            'last_name' => 'Person',
            'email' => Str::random(8).'@example.test',
            'phone' => '1555'.random_int(1000000, 9999999),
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

    public function test_guest_cannot_search_customers(): void
    {
        $this->getJson('/api/v1/admin/platform/customers/search?q=ab')->assertStatus(401);
    }

    public function test_basic_customer_cannot_search_customers(): void
    {
        $basic = $this->customer();

        $this->getJson('/api/v1/admin/platform/customers/search?q=ab', $this->auth($basic))->assertStatus(403);
    }

    public function test_super_admin_can_search_by_email_and_mobile_is_masked(): void
    {
        $target = $this->customer(['email' => 'unique-'.Str::random(6).'@example.test']);
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson(
            '/api/v1/admin/platform/customers/search?q='.urlencode($target->email),
            $this->auth($super)
        )->assertOk();

        $item = collect($response->json('data.items'))->firstWhere('customer_id', $target->customer_id);
        $this->assertNotNull($item);
        $this->assertStringContainsString('*', (string) $item['mobile']);
    }

    public function test_super_admin_can_search_by_mobile(): void
    {
        $target = $this->customer(['phone' => '15559876543']);
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/platform/customers/search?q=15559876543', $this->auth($super))->assertOk();

        $ids = collect($response->json('data.items'))->pluck('customer_id')->all();
        $this->assertContains($target->customer_id, $ids);
    }

    public function test_super_admin_can_search_by_name(): void
    {
        $target = $this->customer(['first_name' => 'Zeldaunique', 'last_name' => 'Searchable']);
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/platform/customers/search?q=Zeldaunique', $this->auth($super))->assertOk();

        $this->assertContains($target->customer_id, collect($response->json('data.items'))->pluck('customer_id')->all());
    }

    public function test_super_admin_can_search_by_account_id(): void
    {
        $target = $this->customer();
        $super = $this->customer(['is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/platform/customers/search?q='.$target->customer_id, $this->auth($super))->assertOk();

        $this->assertContains($target->customer_id, collect($response->json('data.items'))->pluck('customer_id')->all());
    }

    public function test_timeline_combines_sources_and_exposes_no_raw_network_data(): void
    {
        $target = $this->customer();
        $super = $this->customer(['is_super_admin' => true]);

        app(LoginAuditService::class)->recordCustomerSuccess($target->email, $target->customer_id);
        app(PlatformActivityLogger::class)->record('posting_activity', [
            'actor' => $target,
            'category' => 'content',
            'http_status' => 201,
        ]);
        app(PlatformActivityLogger::class)->record('posting_activity', [
            'actor' => $target,
            'category' => 'content',
            'http_status' => 500,
            'error_summary' => 'Safe failure summary',
        ]);

        $response = $this->getJson(
            "/api/v1/admin/platform/customers/{$target->customer_id}/timeline",
            $this->auth($super)
        )->assertOk();

        $sources = collect($response->json('data.items'))->pluck('source')->unique()->values()->all();
        $this->assertContains('activity', $sources);
        $this->assertContains('login', $sources);
        $this->assertSame(1, $response->json('data.failed_operations_count'));

        $body = $response->getContent();
        $this->assertStringNotContainsString('ip_address', $body);
        $this->assertStringNotContainsString('user_agent', $body);
        $this->assertStringNotContainsString('password', $body);
    }

    public function test_unknown_customer_returns_404(): void
    {
        $super = $this->customer(['is_super_admin' => true]);

        $this->getJson('/api/v1/admin/platform/customers/999999999/timeline', $this->auth($super))
            ->assertStatus(404);
    }
}
