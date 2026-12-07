<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\SubscriptionPlan;
use App\Models\UserSubscription;
use App\Models\VisaScholarship;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Plan-based advert expiry and renewal, using resorts_travel_adverts (general group). */
class AdvertExpiryTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Owner',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function advert(Customer $owner, int $ageDays): int
    {
        return DB::table('resorts_travel_adverts')->insertGetId([
            'user_id' => $owner->customer_id, 'title' => 'Beach', 'slug' => Str::random(10), 'advert_type' => 'accommodation',
            'country' => 'UK', 'city' => 'X', 'description' => 'd', 'contact_name' => 'a', 'phone_number' => '1',
            'email' => 'a@b.test', 'is_active' => 1,
            'created_at' => now()->subDays($ageDays), 'updated_at' => now()->subDays($ageDays),
        ]);
    }

    private function live(int $id): bool
    {
        return (bool) DB::table('resorts_travel_adverts')->where('id', $id)->value('is_active');
    }

    public function test_free_advert_expires_after_a_week_and_subscriber_after_30_days(): void
    {
        config(['advert_expiry.starts_on' => now()->subYear()->toDateString()]);
        $free = $this->customer();
        $sub = $this->customer();
        $plan = SubscriptionPlan::where('slug', 'basic')->firstOrFail();
        UserSubscription::create(['user_id' => $sub->customer_id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'expires_at' => now()->addMonth(), 'billing_cycle' => 'monthly', 'amount_paid' => 19.99]);

        $freeOld = $this->advert($free, 8);
        $freeNew = $this->advert($free, 3);
        $subMid = $this->advert($sub, 15);
        $subOld = $this->advert($sub, 31);

        Artisan::call('ads:expire-by-plan');

        $this->assertFalse($this->live($freeOld));
        $this->assertTrue($this->live($freeNew));
        $this->assertTrue($this->live($subMid));
        $this->assertFalse($this->live($subOld));
    }

    public function test_adverts_of_exempt_platform_accounts_never_expire(): void
    {
        config(['advert_expiry.starts_on' => now()->subYear()->toDateString()]);
        $owner = $this->customer();
        config(['advert_expiry.exempt_emails' => [$owner->email]]);
        $exempt = $this->advert($owner, 60);
        $other = $this->advert($this->customer(), 60);

        Artisan::call('ads:expire-by-plan');

        $this->assertTrue($this->live($exempt));
        $this->assertFalse($this->live($other));
    }

    public function test_existing_adverts_start_their_clock_on_the_start_date(): void
    {
        config(['advert_expiry.starts_on' => now()->toDateString()]);
        $id = $this->advert($this->customer(), 200);

        Artisan::call('ads:expire-by-plan');

        $this->assertTrue($this->live($id));
    }

    public function test_member_can_renew_an_expired_advert_once_and_it_counts_as_a_post(): void
    {
        config(['advert_expiry.starts_on' => now()->subYear()->toDateString()]);
        $user = $this->customer();
        Cache::forget('post_count_week:'.$user->customer_id.':'.now()->format('oW'));
        $id = $this->advert($user, 10);
        $id2 = $this->advert($user, 10);
        $id3 = $this->advert($user, 10);
        Artisan::call('ads:expire-by-plan');
        $this->assertFalse($this->live($id));

        $this->putJson("/api/v1/dashboard/adverts/resorts-travel/{$id}/status", ['action' => 'renew'], $this->auth($user))
            ->assertOk();
        $this->assertTrue($this->live($id));
        $this->assertNull(DB::table('resorts_travel_adverts')->where('id', $id)->value('expired_at'));

        // Verified free members get 2 posts a week, so the second renewal fits and the third does not
        $this->putJson("/api/v1/dashboard/adverts/resorts-travel/{$id2}/status", ['action' => 'renew'], $this->auth($user))->assertOk();
        $this->putJson("/api/v1/dashboard/adverts/resorts-travel/{$id3}/status", ['action' => 'renew'], $this->auth($user))->assertStatus(422);
        $this->assertFalse($this->live($id3));
    }

    public function test_cannot_renew_someone_elses_or_a_live_advert(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $id = $this->advert($owner, 1);

        $this->putJson("/api/v1/dashboard/adverts/resorts-travel/{$id}/status", ['action' => 'renew'], $this->auth($other))->assertStatus(422);
        $this->putJson("/api/v1/dashboard/adverts/resorts-travel/{$id}/status", ['action' => 'renew'], $this->auth($owner))->assertStatus(422);
    }

    public function test_visa_hidden_after_its_deadline(): void
    {
        $base = ['status' => 'approved', 'title' => 'v', 'country' => 'UK'];
        $past = VisaScholarship::forceCreate($base + ['deadline' => now()->subDay()->toDateString()]);
        $future = VisaScholarship::forceCreate($base + ['deadline' => now()->addDay()->toDateString()]);

        $ids = VisaScholarship::approved()->pluck('id')->all();
        $this->assertNotContains($past->id, $ids);
        $this->assertContains($future->id, $ids);
    }
}
