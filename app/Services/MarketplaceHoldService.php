<?php

namespace App\Services;

use App\Models\CategoryMoneyFlow;
use App\Models\MarketplaceHold;
use Illuminate\Support\Facades\Schema;

/**
 * Holds the seller's share of a paid sale until the buyer confirms receipt. WWA's own fee is
 * never held. The seller's ledger row stays "held" (not withdrawable) until release.
 */
class MarketplaceHoldService
{
    /** Days before an unconfirmed sale is released automatically. */
    public const DAYS_DIGITAL = 3;
    public const DAYS_PHYSICAL = 14;

    public static function available(): bool
    {
        return Schema::hasTable('marketplace_holds') && Schema::hasTable('category_money_flows');
    }

    /** Call after the sale is recorded in the ledger. No-op when there is no seller share. */
    public function open(string $sourceType, int $sourceId, ?int $buyerId, ?int $sellerId, float $sellerAmount, int $days, string $title = ''): ?MarketplaceHold
    {
        if (! self::available() || ! $sellerId || $sellerAmount < 0.01) {
            return null;
        }

        $hold = MarketplaceHold::firstOrCreate(
            ['source_type' => $sourceType, 'source_id' => $sourceId],
            [
                'buyer_id' => $buyerId,
                'seller_id' => $sellerId,
                'title' => $title,
                'seller_amount' => $sellerAmount,
                'status' => 'held',
                'release_at' => now()->addDays($days),
            ]
        );

        if ($hold->wasRecentlyCreated) {
            $this->setSellerRows($hold, 'held');
        }

        return $hold;
    }

    public function confirm(MarketplaceHold $hold): void
    {
        if ($hold->status !== 'held') {
            return;
        }
        $hold->received_at = now();
        $this->release($hold);
    }

    public function release(MarketplaceHold $hold): void
    {
        if (! in_array($hold->status, ['held', 'disputed'], true)) {
            return;
        }
        $hold->status = 'released';
        $hold->released_at = now();
        $hold->save();
        $this->setSellerRows($hold, 'completed');
    }

    public function dispute(MarketplaceHold $hold, string $reason): void
    {
        if ($hold->status !== 'held') {
            return;
        }
        $hold->status = 'disputed';
        $hold->disputed_at = now();
        $hold->dispute_reason = $reason;
        $hold->save();
    }

    public function refund(MarketplaceHold $hold): void
    {
        if (! in_array($hold->status, ['held', 'disputed'], true)) {
            return;
        }
        $hold->status = 'refunded';
        $hold->released_at = now();
        $hold->save();
        $this->setSellerRows($hold, 'refunded');
    }

    /** Release every held sale whose review window has passed (disputed ones wait for admin). */
    public function releaseDue(): int
    {
        if (! self::available()) {
            return 0;
        }

        $count = 0;
        MarketplaceHold::where('status', 'held')->where('release_at', '<=', now())
            ->each(function (MarketplaceHold $hold) use (&$count) {
                $this->release($hold);
                $count++;
            });

        return $count;
    }

    private function setSellerRows(MarketplaceHold $hold, string $status): void
    {
        CategoryMoneyFlow::query()
            ->where('source_type', $hold->source_type)
            ->where('source_id', (string) $hold->source_id)
            ->where('bucket', CategoryMoneyFlow::BUCKET_SELLER)
            ->update(['status' => $status, 'updated_at' => now()]);
    }
}
