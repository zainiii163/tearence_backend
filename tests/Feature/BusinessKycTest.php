<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Services\CustomerKycService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Business KYC deadline (3 months) and the anti-scam posting guard. */
class BusinessKycTest extends TestCase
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
        ], $extra));
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function business(Customer $owner): CustomerBusiness
    {
        return CustomerBusiness::forceCreate([
            'customer_id' => $owner->customer_id,
            'slug' => 'biz-'.Str::random(6),
            'business_name' => 'Test Biz',
            'business_phone_number' => '123',
            'business_address' => 'London',
            'business_email' => $owner->email,
            'status' => 'active',
        ]);
    }

    public function test_past_deadline_business_reverts_and_approval_restores_it(): void
    {
        $owner = $this->customer([
            'user_type' => 'business',
            'kyc_status' => 'not_verified',
            'business_kyc_deadline_at' => now()->subDay(),
        ]);
        $biz = $this->business($owner);

        Artisan::call('business-kyc:enforce');

        $owner->refresh();
        $this->assertSame('basic', $owner->user_type);
        $this->assertNotNull($owner->business_kyc_reverted_at);
        $this->assertSame('inactive', $biz->fresh()->status);

        app(CustomerKycService::class)->approve($owner);

        $owner->refresh();
        $this->assertSame('business', $owner->user_type);
        $this->assertSame('verified', $owner->kyc_status);
        $this->assertSame('active', $biz->fresh()->status);
    }

    public function test_business_that_submitted_in_time_is_not_reverted(): void
    {
        $owner = $this->customer([
            'user_type' => 'business',
            'kyc_status' => 'pending',
            'business_kyc_deadline_at' => now()->subDay(),
        ]);

        Artisan::call('business-kyc:enforce');

        $this->assertSame('business', $owner->fresh()->user_type);
    }

    public function test_business_submission_needs_owner_id_and_registration(): void
    {
        $owner = $this->customer(['user_type' => 'business', 'business_kyc_deadline_at' => now()->addMonths(3)]);

        $this->postJson('/api/v1/user/kyc-verify', [], $this->auth($owner))->assertStatus(422);
    }

    public function test_user_cannot_set_their_own_account_type(): void
    {
        $user = $this->customer(['user_type' => 'basic']);

        $this->putJson('/api/v1/customer/'.$user->customer_id, ['user_type' => 'business'], $this->auth($user));

        $this->assertSame('basic', $user->fresh()->user_type);
    }

    public function test_restricted_member_is_blocked_from_posting(): void
    {
        $user = $this->customer(['is_restricted' => true]);

        $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user))
            ->assertStatus(403)->assertJson(['code' => 'ACCOUNT_RESTRICTED']);
    }

    public function test_scam_text_is_blocked_and_links_blocked_until_verified(): void
    {
        $user = $this->customer();
        $this->postJson('/api/v1/services', ['title' => 'Nice', 'description' => 'Pay by Western Union first'], $this->auth($user))
            ->assertStatus(422)->assertJson(['code' => 'CONTENT_BLOCKED']);

        $this->postJson('/api/v1/services', ['title' => 'Nice', 'description' => 'See https://example.com now'], $this->auth($user))
            ->assertStatus(422)->assertJson(['code' => 'VERIFICATION_REQUIRED']);

        $verified = $this->customer(['kyc_status' => 'verified', 'kyc_verified_at' => now()]);
        $res = $this->postJson('/api/v1/services', ['title' => 'Nice', 'description' => 'See https://example.com now'], $this->auth($verified));
        $this->assertNotContains($res->json('code'), ['VERIFICATION_REQUIRED', 'CONTENT_BLOCKED']);
    }

    public function test_unverified_member_hits_weekly_post_limit(): void
    {
        $user = $this->customer();
        $key = 'post_count_week:'.$user->customer_id.':'.now()->format('oW');
        Cache::forget($key);

        // A saved post counts; the next attempt that week is refused.
        \App\Services\PostingGuard::recordPost($user);
        $this->assertSame(0, \App\Services\PostingGuard::postsRemaining($user));

        $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user))
            ->assertStatus(429)->assertJson(['code' => 'VERIFICATION_REQUIRED']);
    }

    public function test_failed_post_attempts_do_not_use_the_allowance(): void
    {
        $user = $this->customer();
        $key = 'post_count_week:'.$user->customer_id.':'.now()->format('oW');
        Cache::forget($key);

        // Site Review issue 3: one invalid form used to block a new member for the week.
        for ($i = 0; $i < 3; $i++) {
            $res = $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user));
            $this->assertNotSame(429, $res->status());
            $this->assertGreaterThanOrEqual(400, $res->status());
        }

        $this->assertSame(0, (int) Cache::get($key, 0));
        $this->assertSame(1, \App\Services\PostingGuard::postsRemaining($user));
    }

    public function test_staff_email_skips_posting_limits(): void
    {
        $user = $this->customer();
        config(['app.posting_exempt_emails' => [strtoupper($user->email)]]);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user))->assertStatus(422);
        }
    }

    public function test_verified_unsubscribed_member_gets_two_a_week(): void
    {
        $user = $this->customer(['kyc_status' => 'verified']);
        Cache::forget('post_count_week:'.$user->customer_id.':'.now()->format('oW'));

        \App\Services\PostingGuard::recordPost($user);
        $this->assertSame(1, \App\Services\PostingGuard::postsRemaining($user));
        \App\Services\PostingGuard::recordPost($user);

        $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user))
            ->assertStatus(429)->assertJson(['code' => 'POST_LIMIT_REACHED']);
    }

    public function test_subscriber_gets_plan_monthly_limit(): void
    {
        $user = $this->customer();
        $plan = \App\Models\SubscriptionPlan::where('slug', 'basic')->firstOrFail();
        \App\Models\UserSubscription::create([
            'user_id' => $user->customer_id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now(), 'expires_at' => now()->addMonth(), 'billing_cycle' => 'monthly', 'amount_paid' => 19.99,
        ]);
        Cache::forget('post_count_month:'.$user->customer_id.':'.now()->format('Ym'));

        for ($i = 0; $i < 4; $i++) {
            $res = $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user));
            $this->assertNotSame(429, $res->status());
            \App\Services\PostingGuard::recordPost($user); // as if each post had been saved
        }

        $this->postJson('/api/v1/services', ['title' => 'x'], $this->auth($user))
            ->assertStatus(429)->assertJson(['code' => 'POST_LIMIT_REACHED']);
    }

    public function test_kyc_status_gives_one_answer_for_the_banner_and_posting(): void
    {
        $owner = $this->customer(['user_type' => 'business', 'business_kyc_deadline_at' => now()->addDays(90)]);
        Cache::forget('post_count_week:'.$owner->customer_id.':'.now()->format('oW'));

        $data = $this->getJson('/api/v1/user/kyc-status', $this->auth($owner))->assertOk()->json('data');
        $this->assertSame(90, $data['business_days_left']);
        $this->assertTrue($data['business_kyc_required']);
        $this->assertSame(1, $data['posts_left']);
        $this->assertFalse($data['posting_needs_id']);
    }

    public function test_kyc_status_says_id_is_needed_once_the_free_post_is_used(): void
    {
        $member = $this->customer();
        Cache::forget('post_count_week:'.$member->customer_id.':'.now()->format('oW'));
        \App\Services\PostingGuard::recordPost($member);

        $data = $this->getJson('/api/v1/user/kyc-status', $this->auth($member))->assertOk()->json('data');
        $this->assertFalse($data['business_kyc_required']);
        $this->assertSame(0, $data['posts_left']);
        $this->assertTrue($data['posting_needs_id']);
        $this->assertTrue($data['kyc_required']);
    }
}
