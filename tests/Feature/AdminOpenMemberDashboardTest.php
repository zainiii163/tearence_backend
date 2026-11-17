<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** The token behind the admin "Open dashboard" button lasts 30 minutes and signs in as the member. */
class AdminOpenMemberDashboardTest extends TestCase
{
    use DatabaseTransactions;

    public function test_short_lived_token_signs_in_as_the_member(): void
    {
        $member = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Member',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);

        // Same calls the admin action makes
        $guard = auth('api');
        $guard->setTTL(30);
        $token = $guard->login($member);
        $guard->setTTL((int) config('jwt.ttl', 60));

        $payload = JWTAuth::setToken($token)->getPayload();
        $this->assertEqualsWithDelta(30 * 60, $payload->get('exp') - $payload->get('iat'), 5);
        $this->assertSame((string) $member->customer_id, (string) $payload->get('sub'));

        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v1/business/dashboard-stats?category=business')
            ->assertOk();
    }
}
