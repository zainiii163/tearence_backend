<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Support\AdminIdentity;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Canonical dual-guard admin access for the platform analytics workspaces. */
class PlatformAdminAccessTest extends TestCase
{
    use DatabaseTransactions;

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

    private function user(array $extra = []): User
    {
        return User::forceCreate(array_merge([
            'user_uid' => Str::random(13),
            'first_name' => 'Admin',
            'last_name' => 'User',
            'email' => Str::random(8).'@example.test',
            'password' => bcrypt('secret'),
        ], $extra));
    }

    private function auth($actor): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($actor)];
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson('/api/v1/admin/platform/analytics')->assertStatus(401);
    }

    public function test_customer_super_admin_can_read_analytics(): void
    {
        $customer = $this->customer(['is_super_admin' => true]);

        $this->getJson('/api/v1/admin/platform/analytics', $this->auth($customer))
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_users_table_super_admin_can_read_analytics(): void
    {
        $user = $this->user(['role' => 'admin', 'is_super_admin' => true]);

        $this->getJson('/api/v1/admin/platform/analytics', $this->auth($user))
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_admin_role_customer_without_super_flag_is_rejected(): void
    {
        $customer = $this->customer(['role' => 'admin', 'is_super_admin' => false]);

        $this->getJson('/api/v1/admin/platform/analytics', $this->auth($customer))->assertStatus(403);
    }

    public function test_users_admin_without_analytics_permission_is_rejected(): void
    {
        $user = $this->user([
            'role' => 'admin',
            'is_super_admin' => false,
            'can_view_analytics' => false,
            'can_manage_dashboard' => false,
        ]);

        $this->getJson('/api/v1/admin/platform/analytics', $this->auth($user))->assertStatus(403);
    }

    public function test_users_security_log_permission_grants_sensitive_search(): void
    {
        $user = $this->user([
            'role' => 'user',
            'is_admin' => false,
            'is_super_admin' => false,
            'can_manage_dashboard' => true,
            'can_view_security_logs' => true,
        ]);

        $this->getJson('/api/v1/admin/platform/customers/search?q=ab', $this->auth($user))->assertOk();
    }

    public function test_customer_role_admin_cannot_read_sensitive_customer_logs(): void
    {
        $customer = $this->customer(['role' => 'admin', 'is_super_admin' => false]);

        $this->getJson('/api/v1/admin/platform/customers/search?q=ab', $this->auth($customer))
            ->assertStatus(403);
    }

    public function test_users_token_does_not_gain_access_to_legacy_jwt_auth_routes(): void
    {
        $user = $this->user(['role' => 'admin', 'is_super_admin' => true]);

        $response = $this->getJson('/api/v1/admin/category-posts/pending', $this->auth($user));

        // Legacy routes keep the customer-scoped jwt.auth middleware; a users
        // token must not be reinterpreted as a customer identity.
        $this->assertContains($response->status(), [401, 403]);
    }

    public function test_hardcoded_customer_id_and_email_exceptions_are_not_used_for_sensitive_access(): void
    {
        $customer = (new Customer)->forceFill([
            'customer_id' => 1,
            'email' => 'member@example.test',
            'role' => null,
            'is_super_admin' => false,
        ]);
        $user = (new User)->forceFill([
            'email' => 'admin@worldwideadverts.com',
            'role' => 'user',
            'is_admin' => false,
            'is_super_admin' => false,
        ]);

        $this->assertFalse(AdminIdentity::canViewSensitiveLogs($customer));
        $this->assertFalse(AdminIdentity::canViewAnalytics($customer));
        $this->assertFalse(AdminIdentity::canViewAnalytics($user));
    }
}
