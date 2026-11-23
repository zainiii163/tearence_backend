<?php

namespace Tests\Feature;

use App\Models\CryptoPayment;
use App\Services\PaymentVerificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

/** A crypto notification can only complete an invoice this site created, and only when signed. */
class CryptoWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private function forged(string $id = '555000111'): array
    {
        return ['payment_id' => $id, 'payment_status' => 'finished', 'price_amount' => 12, 'price_currency' => 'usd'];
    }

    private function accepted(string $ledgerId, float $amount): bool
    {
        try {
            app(PaymentVerificationService::class)->assertVerifiedPayment($ledgerId, $amount, 'USD', 'business_template', 1, 1);

            return true;
        } catch (RuntimeException $e) {
            return false;
        }
    }

    public function test_unsigned_notification_is_refused_on_the_live_site(): void
    {
        config(['crypto.nowpayments.ipn_secret' => '']);
        $this->app['env'] = 'production';

        $this->postJson('/api/v1/crypto/webhook', $this->forged('555000111'))->assertStatus(503);

        $this->assertFalse($this->accepted('NP-555000111', 12));
    }

    public function test_notification_for_an_unknown_payment_is_ignored(): void
    {
        config(['crypto.nowpayments.ipn_secret' => '']);

        $this->postJson('/api/v1/crypto/webhook', $this->forged('555000222'))
            ->assertOk()->assertJson(['ignored' => true]);

        $this->assertFalse($this->accepted('NP-555000222', 12));
    }

    public function test_wrong_signature_is_rejected_when_a_secret_is_set(): void
    {
        config(['crypto.nowpayments.ipn_secret' => 'test-secret']);

        $this->postJson('/api/v1/crypto/webhook', $this->forged('555000333'), ['x-nowpayments-sig' => 'bad'])
            ->assertStatus(401);
    }

    public function test_signed_notification_completes_our_invoice_at_the_invoiced_amount(): void
    {
        config(['crypto.nowpayments.ipn_secret' => 'test-secret']);
        CryptoPayment::create([
            'ledger_id' => 'NP-555000444', 'provider_invoice_id' => '555000444',
            'amount' => 12, 'currency' => 'USD', 'status' => 'waiting',
        ]);
        Cache::put('crypto_invoice:NP-555000444', ['amount' => 12, 'currency' => 'USD', 'status' => 'waiting'], now()->addHour());

        // The notification claims a smaller amount than we invoiced
        $payload = ['payment_id' => '555000444', 'payment_status' => 'finished', 'price_amount' => 1, 'price_currency' => 'usd'];
        $sorted = $payload;
        ksort($sorted);
        $sig = hash_hmac('sha512', json_encode($sorted, JSON_UNESCAPED_SLASHES), 'test-secret');

        $this->postJson('/api/v1/crypto/webhook', $payload, ['x-nowpayments-sig' => $sig])->assertOk();

        $this->assertNotNull(CryptoPayment::where('ledger_id', 'NP-555000444')->first()->completed_at);
        $this->assertTrue($this->accepted('NP-555000444', 12));
        $this->assertSame(12.0, (float) Cache::get('crypto_completed_order:NP-555000444')['amount']);
    }
}
