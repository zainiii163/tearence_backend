<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\SubscriptionPlan;
use App\Models\UserSubscription;
use App\Services\OnboardingPromoCreditService;
use App\Services\PaymentVerificationService;
use App\Services\SubscriptionMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Three-tier membership (Clive, Oct 2026): Basic $19.99/$150, Standard $29.99/$200,
 * Premium $39.99/$250; monthly advert allowances as promo credits; templates, calculators,
 * marketing tools and 4 business-page adverts for members.
 */
class MembershipSubscriptionTest extends TestCase
{
    use DatabaseTransactions;

    /** Amounts the fake PayPal check was asked to verify. */
    private array $verified = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->app->instance(PaymentVerificationService::class, new class($test) extends PaymentVerificationService {
            public function __construct(private $test) {}

            public function assertVerifiedPayment(string $paymentId, float $expectedAmount, string $expectedCurrency = 'USD', ?string $purchaseType = null, string|int|null $purchaseId = null, ?int $userId = null): array
            {
                if ($paymentId === 'DECLINED') {
                    throw new RuntimeException('Payment is not completed with the provider (status: DECLINED).');
                }
                $this->test->recordVerified($expectedAmount);

                return ['payment_id' => $paymentId, 'provider' => 'paypal', 'amount' => $expectedAmount, 'currency' => $expectedCurrency, 'status' => 'completed'];
            }
        });
    }

    public function recordVerified(float $amount): void
    {
        $this->verified[] = $amount;
    }

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Mia',
            'last_name' => 'Member',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(),
        ]);
    }

    private function auth(Customer $c): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function plan(string $slug): SubscriptionPlan
    {
        return SubscriptionPlan::where('slug', $slug)->firstOrFail();
    }

    public function test_plans_match_the_agreed_prices_and_need_sign_in(): void
    {
        $this->getJson('/api/v1/subscriptions/plans')->assertUnauthorized();

        $plans = collect($this->getJson('/api/v1/subscriptions/plans', $this->auth($this->customer()))
            ->assertOk()->json('plans'))->keyBy('slug');

        $this->assertSame(['basic', 'standard', 'premium'], $plans->keys()->all());
        $this->assertEquals([19.99, 150.0], [$plans['basic']['price_monthly'], $plans['basic']['price_yearly']]);
        $this->assertEquals([29.99, 200.0], [$plans['standard']['price_monthly'], $plans['standard']['price_yearly']]);
        $this->assertEquals([39.99, 250.0], [$plans['premium']['price_monthly'], $plans['premium']['price_yearly']]);
        $this->assertSame(['paid' => 2, 'promoted' => 1, 'featured' => 0, 'sponsored' => 0, 'banner' => 1], $plans['basic']['monthly_allowance']);
        $this->assertFalse($plans['basic']['marketing_tools']);
        $this->assertTrue($plans['standard']['marketing_tools']);
        $this->assertSame(['paid' => 2, 'promoted' => 2, 'featured' => 2, 'sponsored' => 2, 'banner' => 3], $plans['premium']['monthly_allowance']);
        $this->assertSame(4, $plans['premium']['business_page_ads']);
    }

    public function test_premium_yearly_charges_250_and_grants_this_months_ads(): void
    {
        $member = $this->customer();

        $res = $this->postJson('/api/v1/subscriptions/purchase', [
            'plan_id' => $this->plan('premium')->id,
            'billing_cycle' => 'yearly',
            'payment_id' => 'PAYPAL-ORDER-123',
        ], $this->auth($member))->assertOk();

        $this->assertSame([250.0], $this->verified);
        $this->assertSame('yearly', $res->json('subscription.billing_cycle'));
        $allowance = collect($res->json('subscription.allowance'))->pluck('remaining', 'tier')->all();
        $this->assertSame(['paid' => 2, 'promoted' => 2, 'featured' => 2, 'sponsored' => 2, 'banner' => 3], $allowance);
        $this->assertTrue($res->json('subscription.features.templates'));

        $sub = UserSubscription::where('user_id', $member->customer_id)->first();
        $this->assertEqualsWithDelta(now()->addYear()->timestamp, $sub->expires_at->timestamp, 5);
    }

    public function test_declined_payment_creates_no_membership(): void
    {
        $member = $this->customer();
        $this->postJson('/api/v1/subscriptions/purchase', [
            'plan_id' => $this->plan('basic')->id, 'billing_cycle' => 'monthly', 'payment_id' => 'DECLINED',
        ], $this->auth($member))->assertStatus(422);

        $this->assertSame(0, UserSubscription::where('user_id', $member->customer_id)->count());
        $this->assertFalse($this->getJson('/api/v1/subscriptions/status', $this->auth($member))->json('active'));
    }

    public function test_membership_credits_pay_for_a_paid_ad_and_refill_next_month_once(): void
    {
        $member = $this->customer();
        $service = app(SubscriptionMembershipService::class);
        $sub = $service->subscribe($member, $this->plan('basic'), 'yearly', ['payment_id' => 'X1']);
        $credits = app(OnboardingPromoCreditService::class);

        $this->assertTrue($credits->consumeCredit($member->customer_id, 'paid', 'buy-sell', 'a1')['ok']);
        $this->assertTrue($credits->consumeCredit($member->customer_id, 'paid', 'buy-sell', 'a2')['ok']);
        $this->assertFalse($credits->consumeCredit($member->customer_id, 'paid', 'buy-sell', 'a3')['ok']);
        $this->assertFalse($credits->hasCredit($member->customer_id, 'featured')); // Basic has none

        // A month later the allowance refills, exactly once
        $next = CarbonImmutable::now()->addMonth()->addDay();
        $sub->refresh()->load('plan');
        $service->ensureMonthlyCredits($sub, $next);
        $service->ensureMonthlyCredits($sub->refresh()->load('plan'), $next);
        $this->assertSame(4, (int) DB::table('customer_promo_credits')->where('user_subscription_id', $sub->id)->where('tier', 'paid')->sum('quantity_total'));
    }

    public function test_members_download_site_templates_free_others_pay(): void
    {
        $templateId = DB::table('business_templates')->insertGetId([
            'user_id' => null, 'title' => 'Business plan pack', 'slug' => 'bp-'.Str::random(5),
            'vertical' => 'business', 'category_slug' => 'default', 'price' => 29, 'currency' => 'USD',
            'template_type' => 'business_plan', 'file_url' => '/templates/business-plan.html',
            'status' => 'active', 'is_catalog' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $nonMember = $this->customer();
        $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $templateId], $this->auth($nonMember))
            ->assertJsonPath('data.payment_status', 'pending');

        $member = $this->customer();
        app(SubscriptionMembershipService::class)->subscribe($member, $this->plan('basic'), 'monthly', ['payment_id' => 'X2']);
        $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $templateId], $this->auth($member))
            ->assertJsonPath('data.payment_status', 'completed')
            ->assertJsonPath('message', 'Included in your membership.');
        $this->assertEquals(0, DB::table('template_purchases')->where('customer_id', $member->customer_id)->value('price_paid'));
    }

    public function test_renewing_the_same_plan_adds_time_instead_of_restarting(): void
    {
        $member = $this->customer();
        $service = app(SubscriptionMembershipService::class);
        $first = $service->subscribe($member, $this->plan('standard'), 'monthly', ['payment_id' => 'R1']);
        $firstEnd = $first->expires_at->copy();

        $renewed = $service->subscribe($member, $this->plan('standard'), 'monthly', ['payment_id' => 'R2']);

        $this->assertSame($first->id, $renewed->id);
        $this->assertEquals($firstEnd->copy()->addMonth()->toDateString(), $renewed->expires_at->toDateString());
        $this->assertSame(1, UserSubscription::where('user_id', $member->customer_id)->count());
    }

    public function test_cancelled_membership_keeps_benefits_until_the_end_date(): void
    {
        $member = $this->customer();
        app(SubscriptionMembershipService::class)->subscribe($member, $this->plan('standard'), 'monthly', ['payment_id' => 'X3']);

        $this->postJson('/api/v1/subscriptions/cancel', [], $this->auth($member))->assertOk();
        $status = $this->getJson('/api/v1/subscriptions/status', $this->auth($member))->json();
        $this->assertTrue($status['active']);
        $this->assertSame('cancelled', $status['subscription']['status']);
        $this->assertTrue($status['features']['marketing_tools']);
    }

    public function test_business_page_shows_up_to_four_adverts_only_for_members(): void
    {
        $owner = $this->customer();
        $businessId = DB::table('customer_business')->insertGetId([
            'customer_id' => $owner->customer_id, 'slug' => 'mia-'.Str::random(5), 'business_name' => "Mia's Shop",
            'business_phone_number' => '0100', 'business_address' => '1 High St', 'business_email' => 'shop@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (range(1, 5) as $i) {
            DB::table('buysell_adverts')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $owner->customer_id, 'title' => "Item {$i}",
                'description' => 'x', 'category_id' => (string) Str::uuid(), 'condition' => 'good', 'price' => 10 * $i,
                'currency' => 'GBP', 'country' => 'UK', 'seller_name' => 'Mia', 'seller_email' => 'm@example.test',
                'images' => '[]', 'status' => 'active', 'created_at' => now()->subMinutes($i), 'updated_at' => now(),
            ]);
        }

        $this->getJson("/api/v1/business/{$businessId}/member-adverts")->assertOk()->assertJsonCount(0, 'data');

        app(SubscriptionMembershipService::class)->subscribe($owner, $this->plan('basic'), 'monthly', ['payment_id' => 'X4']);
        $this->getJson("/api/v1/business/{$businessId}/member-adverts")->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.title', 'Item 1');
    }

    public function test_banner_allowance_grows_with_each_tier_and_shows_in_the_plan_list(): void
    {
        $this->assertSame(1, (int) $this->plan('basic')->banner_posts);
        $this->assertSame(2, (int) $this->plan('standard')->banner_posts);
        $this->assertSame(3, (int) $this->plan('premium')->banner_posts);

        $c = $this->customer();
        $this->postJson('/api/v1/subscriptions/purchase', [
            'plan_id' => $this->plan('standard')->id, 'billing_cycle' => 'monthly', 'payment_id' => 'PAY-BANNER-STD',
        ], $this->auth($c))->assertOk();

        $this->getJson('/api/v1/banner-ads/credits', $this->auth($c))
            ->assertOk()
            ->assertJsonPath('data.banner_credits_total', 2)
            ->assertJsonPath('data.banner_credits_remaining', 2);
    }

    public function test_banner_credit_posts_a_banner_without_payment_and_runs_out(): void
    {
        $c = $this->customer();
        $this->postJson('/api/v1/subscriptions/purchase', [
            'plan_id' => $this->plan('basic')->id, 'billing_cycle' => 'monthly', 'payment_id' => 'PAY-BANNER-BASIC',
        ], $this->auth($c))->assertOk();

        $categoryId = DB::table('banner_categories')->value('id');
        $this->assertNotNull($categoryId, 'local DB needs a banner category');
        $payload = [
            'title' => 'Member banner '.Str::random(5), 'business_name' => 'Mia Ltd', 'email' => 'mia@example.test',
            'banner_type' => 'image', 'banner_size' => '300x250', 'banner_image' => 'banner-images/x.webp',
            'destination_link' => 'https://example.test/offer?ref=abc', 'banner_category_id' => $categoryId,
            'country' => 'United Kingdom', 'promotion_tier' => 'standard', 'promotion_price' => 0,
            'use_subscription_credit' => true,
        ];

        $first = $this->postJson('/api/v1/banner-ads', $payload, $this->auth($c));
        $first->assertCreated()->assertJsonPath('payment_required', false)->assertJsonPath('used_subscription_credit', true);
        $this->assertDatabaseHas('banner_ads', [
            'id' => $first->json('data.id'), 'status' => 'pending', 'is_active' => 0,
            'destination_link' => 'https://example.test/offer?ref=abc',
        ]);
        $this->assertNotNull(DB::table('banner_ads')->where('id', $first->json('data.id'))->value('paid_at'));

        // Basic has one banner a month: the second one is refused and not created
        $count = DB::table('banner_ads')->count();
        $payload['title'] = 'Second '.Str::random(5);
        $this->postJson('/api/v1/banner-ads', $payload, $this->auth($c))->assertStatus(422);
        $this->assertSame($count, DB::table('banner_ads')->count());

        $this->getJson('/api/v1/banner-ads/credits', $this->auth($c))->assertJsonPath('data.banner_credits_remaining', 0);
    }

    public function test_banner_credit_is_refused_without_a_membership(): void
    {
        $c = $this->customer();
        $categoryId = DB::table('banner_categories')->value('id');
        $this->postJson('/api/v1/banner-ads', [
            'title' => 'No member '.Str::random(5), 'business_name' => 'Mia Ltd', 'email' => 'mia@example.test',
            'banner_type' => 'image', 'banner_size' => '728x90', 'banner_image' => 'banner-images/x.webp',
            'destination_link' => 'https://example.test', 'banner_category_id' => $categoryId,
            'country' => 'United Kingdom', 'promotion_tier' => 'standard', 'promotion_price' => 0,
            'use_subscription_credit' => true,
        ], $this->auth($c))->assertStatus(422);
    }
}
