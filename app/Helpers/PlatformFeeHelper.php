<?php

namespace App\Helpers;

class PlatformFeeHelper
{
    /** WWA's cut of a sale: the category's own rate when set (e.g. services 10%), else the platform rate. */
    public static function percent(?string $categoryKey = null): float
    {
        $byCategory = (array) config('commerce.category_fee_percent', []);
        if ($categoryKey !== null && isset($byCategory[$categoryKey])) {
            return (float) $byCategory[$categoryKey];
        }

        return (float) config('commerce.platform_fee_percent', 15);
    }

    /**
     * @return array{fee_percent: float, platform_fee: float, seller_amount: float}
     */
    public static function split(float|int|string $total, ?string $categoryKey = null): array
    {
        $total = round((float) $total, 2);
        $percent = self::percent($categoryKey);
        $platformFee = round($total * ($percent / 100), 2);
        $sellerAmount = round(max(0, $total - $platformFee), 2);

        return [
            'fee_percent' => $percent,
            'platform_fee' => $platformFee,
            'seller_amount' => $sellerAmount,
        ];
    }
}
