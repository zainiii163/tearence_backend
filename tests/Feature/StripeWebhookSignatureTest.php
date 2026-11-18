<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The Stripe webhook only records a payment when the request is signed with our secret. */
class StripeWebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    private function event(string $id = 'pi_test_123'): string
    {
        return json_encode([
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => $id, 'amount_received' => 1500, 'currency' => 'usd']],
        ]);
    }

    private function sign(string $payload, ?int $time = null, string $secret = self::SECRET): string
    {
        $time = $time ?? time();

        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, $secret);
    }

    private function sendWebhook(string $payload, ?string $signature)
    {
        config(['stripe.webhook_secret' => self::SECRET]);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== null) {
            $headers['HTTP_STRIPE_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/v1/stripe/webhook', [], [], [], $headers, $payload);
    }

    public function test_valid_signature_is_accepted_and_payment_recorded(): void
    {
        $payload = $this->event('pi_ok_1');
        $this->sendWebhook($payload, $this->sign($payload))->assertOk()->assertJsonPath('received', true);
        $this->assertNotNull(Cache::get('paypal_completed_order:pi_ok_1'));
    }

    public function test_forged_old_or_missing_signature_is_refused_and_nothing_recorded(): void
    {
        $payload = $this->event('pi_bad_1');
        $this->sendWebhook($payload, 't='.time().',v1='.str_repeat('a', 64))->assertStatus(400);
        $this->sendWebhook($payload, $this->sign($payload, time() - 3600))->assertStatus(400);
        $this->sendWebhook($payload, $this->sign($payload, null, 'whsec_other'))->assertStatus(400);
        $this->sendWebhook($payload, null)->assertStatus(400);
        $this->assertNull(Cache::get('paypal_completed_order:pi_bad_1'));
    }
}
