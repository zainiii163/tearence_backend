<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\SubscriptionPlan;
use App\Models\UserSubscription;
use App\Services\PaymentVerificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** A paid membership is activated by Stripe's signed webhook, exactly once, even if the app also confirms it. */
class StripeWebhookMembershipTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'whsec_unit_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['stripe.webhook_secret' => self::SECRET]);
    }

    private function customer(): Customer
    {
        return Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
    }

    private function plan(): SubscriptionPlan
    {
        $plan = SubscriptionPlan::query()->where('is_active', true)->whereNotNull('price_yearly')->first();
        if (! $plan) {
            $this->markTestSkipped('No active plan with a yearly price on this database.');
        }

        return $plan;
    }

    private function deliver(string $paymentId, Customer $c, SubscriptionPlan $plan, float $amount, array $meta = [], ?string $signature = null)
    {
        $body = json_encode(['type' => 'payment_intent.succeeded', 'data' => ['object' => [
            'id' => $paymentId, 'amount' => (int) round($amount * 100), 'amount_received' => (int) round($amount * 100), 'currency' => 'usd',
            'metadata' => $meta + ['wwa' => '1', 'upsell_type' => 'subscription', 'upsell_id' => (string) $plan->id, 'user_id' => (string) $c->customer_id],
        ]]]);
        $t = time();
        $header = $signature ?? 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, self::SECRET);

        return $this->call('POST', '/api/v1/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $header], $body);
    }

    public function test_webhook_activates_a_monthly_membership_once(): void
    {
        [$c, $plan, $pid] = [$this->customer(), $this->plan(), 'pi_test_'.Str::random(12)];

        $this->deliver($pid, $c, $plan, (float) $plan->price)->assertOk();
        $first = UserSubscription::where('user_id', $c->customer_id)->get();
        $this->assertCount(1, $first);
        $this->assertSame('active', $first[0]->status);
        $this->assertSame('monthly', $first[0]->billing_cycle);
        $this->assertSame($pid, $first[0]->payment_id);

        // Stripe delivers the same event again: no second period
        $this->deliver($pid, $c, $plan, (float) $plan->price)->assertOk();
        $again = UserSubscription::where('user_id', $c->customer_id)->get();
        $this->assertCount(1, $again);
        $this->assertEquals($first[0]->expires_at, $again[0]->expires_at);
    }

    public function test_webhook_activates_a_yearly_membership_when_the_amount_is_the_yearly_price(): void
    {
        [$c, $plan] = [$this->customer(), $this->plan()];

        $this->deliver('pi_test_'.Str::random(12), $c, $plan, (float) $plan->price_yearly)->assertOk();

        $sub = UserSubscription::where('user_id', $c->customer_id)->firstOrFail();
        $this->assertSame('yearly', $sub->billing_cycle);
        $this->assertTrue($sub->expires_at->greaterThan(now()->addMonths(11)));
    }

    public function test_webhook_ignores_a_payment_whose_amount_matches_no_price(): void
    {
        [$c, $plan] = [$this->customer(), $this->plan()];

        $this->deliver('pi_test_'.Str::random(12), $c, $plan, 5.00)->assertOk();

        $this->assertSame(0, UserSubscription::where('user_id', $c->customer_id)->count());
    }

    public function test_webhook_ignores_payments_that_are_not_memberships(): void
    {
        [$c, $plan] = [$this->customer(), $this->plan()];

        $this->deliver('pi_test_'.Str::random(12), $c, $plan, (float) $plan->price, ['upsell_type' => 'featured'])->assertOk();

        $this->assertSame(0, UserSubscription::where('user_id', $c->customer_id)->count());
    }

    public function test_webhook_with_a_bad_signature_activates_nothing(): void
    {
        [$c, $plan] = [$this->customer(), $this->plan()];

        $this->deliver('pi_test_'.Str::random(12), $c, $plan, (float) $plan->price, [], 't='.time().',v1=deadbeef')->assertStatus(400);

        $this->assertSame(0, UserSubscription::where('user_id', $c->customer_id)->count());
    }

    public function test_the_app_confirming_after_the_webhook_does_not_add_a_second_period(): void
    {
        [$c, $plan, $pid] = [$this->customer(), $this->plan(), 'pi_test_'.Str::random(12)];
        $this->deliver($pid, $c, $plan, (float) $plan->price)->assertOk();
        $expires = UserSubscription::where('user_id', $c->customer_id)->value('expires_at');

        $this->postJson('/api/v1/subscriptions/purchase', [
            'plan_id' => $plan->id, 'billing_cycle' => 'monthly', 'payment_id' => $pid, 'payment_method' => 'stripe',
        ], ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)])->assertOk();

        $subs = UserSubscription::where('user_id', $c->customer_id)->get();
        $this->assertCount(1, $subs);
        $this->assertEquals($expires, $subs[0]->expires_at);
    }

    public function test_repeating_the_app_confirmation_does_not_extend_the_membership(): void
    {
        [$c, $plan, $pid] = [$this->customer(), $this->plan(), 'pi_test_'.Str::random(12)];
        app(PaymentVerificationService::class)->rememberCompletedOrder($pid, ['status' => 'COMPLETED', 'amount' => (float) $plan->price, 'currency' => 'USD', 'provider' => 'stripe']);
        $payload = ['plan_id' => $plan->id, 'billing_cycle' => 'monthly', 'payment_id' => $pid, 'payment_method' => 'stripe'];
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];

        $this->postJson('/api/v1/subscriptions/purchase', $payload, $headers)->assertOk();
        $expires = UserSubscription::where('user_id', $c->customer_id)->value('expires_at');
        $this->postJson('/api/v1/subscriptions/purchase', $payload, $headers)->assertOk();

        $subs = UserSubscription::where('user_id', $c->customer_id)->get();
        $this->assertCount(1, $subs);
        $this->assertEquals($expires, $subs[0]->expires_at, 'the same payment must not add another month');
    }
}
