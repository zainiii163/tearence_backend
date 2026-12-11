<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Site Review issues 2 and 13: the server decides the account type and hides internal fields. */
class AccountTypeTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(array $extra = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Ada',
            'last_name' => 'Owner',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(),
            'ip_address' => '203.0.113.7',
            'is_super_admin' => 0,
        ], $extra));
    }

    private function auth(Customer $c): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    public function test_profile_reports_basic_and_hides_internal_fields(): void
    {
        $member = $this->customer(['user_type' => 'basic']);

        $data = $this->getJson('/api/v1/auth/user-profile', $this->auth($member))->assertOk()->json('data');

        $this->assertSame('basic', $data['account_type']);
        foreach (['access_token', 'ip_address', 'is_super_admin', 'stripe_account_id', 'kyc_documents', 'password_hash'] as $field) {
            $this->assertArrayNotHasKey($field, $data);
        }
    }

    public function test_basic_member_cannot_open_business_dashboard_stats(): void
    {
        $member = $this->customer(['user_type' => 'basic']);

        $this->getJson('/api/v1/business/dashboard-stats?category=services', $this->auth($member))
            ->assertStatus(403)->assertJson(['code' => 'BUSINESS_ACCOUNT_REQUIRED']);
    }

    public function test_business_account_and_upgraded_member_are_business(): void
    {
        $business = $this->customer(['user_type' => 'business']);
        $this->getJson('/api/v1/business/dashboard-stats?category=services', $this->auth($business))->assertOk();

        $upgraded = $this->customer(['user_type' => 'basic']);
        CustomerBusiness::forceCreate([
            'customer_id' => $upgraded->customer_id,
            'slug' => 'biz-'.Str::random(6),
            'business_name' => 'Bag Shop',
            'business_phone_number' => '123',
            'business_address' => '',
            'business_email' => $upgraded->email,
            'status' => 'active',
        ]);
        $this->assertTrue($upgraded->isBusinessAccount());

        $reverted = $this->customer(['user_type' => 'basic', 'business_kyc_reverted_at' => now()]);
        $this->assertFalse($reverted->isBusinessAccount());
    }
}
