<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\SellerMarketplacePayout;
use RuntimeException;

/**
 * Sends an approved provider payout to their Stripe Connect account.
 */
class StripePayoutService
{
    public function __construct(
        private StripeClient $stripe,
        private CategoryMoneyFlowService $ledger,
    ) {
    }

    public function approveAndSend(SellerMarketplacePayout $payout): SellerMarketplacePayout
    {
        if ($payout->method !== 'stripe' || ! in_array($payout->status, ['pending', 'processing'], true)) {
            throw new RuntimeException('This payout cannot be sent through Stripe.');
        }
        if (! empty($payout->provider_payout_id)) {
            throw new RuntimeException('This payout was already sent.');
        }

        $customer = Customer::find($payout->user_id);
        $accountId = (string) ($customer->stripe_account_id ?? '');
        if ($accountId === '') {
            throw new RuntimeException('The provider has not connected a Stripe account.');
        }

        // Stripe is the source of truth for whether the account can receive money.
        $account = $this->stripe->retrieveAccount($accountId);
        if (! ($account['payouts_enabled'] ?? false)) {
            throw new RuntimeException('The provider has not finished their Stripe setup.');
        }

        $transfer = $this->stripe->createTransfer([
            'amount' => (int) round(((float) $payout->amount) * 100),
            'currency' => strtolower($payout->currency ?: 'USD'),
            'destination' => $accountId,
            'description' => 'WWA provider payout '.$payout->reference,
            'metadata' => ['payout_reference' => (string) $payout->reference],
        ], 'wwa-payout-'.$payout->id);

        $payout->update([
            'status' => 'paid',
            'paid_at' => now(),
            'provider' => 'stripe',
            'provider_payout_id' => (string) ($transfer['id'] ?? ''),
        ]);

        $this->ledger->recordSellerPayout(
            'other',
            (float) $payout->amount,
            'seller_marketplace_payout',
            $payout->id,
            (int) $payout->user_id,
            $payout->reference,
            $payout->currency ?: 'USD',
            'Seller payout sent via Stripe'
        );

        return $payout->fresh();
    }
}
