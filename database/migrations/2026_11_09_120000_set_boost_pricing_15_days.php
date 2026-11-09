<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nov 2026: every listing boost runs 15 days.
 * Boost (tier "paid") $10, Featured $20, Promoted $25, Sponsored $30.
 */
return new class extends Migration
{
    private const NEW = [
        'paid' => [10.00, 1, 'Boost your advert for 15 days', ['Search priority', 'Boost badge', '15 days live']],
        'featured' => [20.00, 2, 'Top of category for 15 days', ['Top of category', 'Featured badge', 'Priority search', '15 days live']],
        'promoted' => [25.00, 3, 'Highlighted promotion for 15 days', ['Highlighted card', 'Above standard', 'Promoted badge', '15 days live']],
        'sponsored' => [30.00, 4, 'Maximum visibility for 15 days', ['Homepage placement', 'Category top', 'Sponsored badge', '15 days live']],
    ];

    private const OLD = [
        'paid' => [10.00, 1, 'Paid listing for 1 week', ['Search priority', 'Paid badge', '1 week live']],
        'promoted' => [20.00, 2, 'Highlighted promotion for 1 week', ['Highlighted card', 'Above standard', 'Promoted badge', '1 week live']],
        'featured' => [30.00, 3, 'Top of category for 1 week', ['Top of category', 'Featured badge', 'Priority search', '1 week live']],
        'sponsored' => [40.00, 4, 'Maximum visibility for 1 week', ['Homepage placement', 'Category top', 'Sponsored badge', '1 week live']],
    ];

    public function up(): void
    {
        $this->apply(self::NEW, 15, 'Paid Advert', 'Boost');
    }

    public function down(): void
    {
        $this->apply(self::OLD, 7, 'Boost', 'Paid Advert');
    }

    private function apply(array $plans, int $days, string $fromName, string $toName): void
    {
        if (! Schema::hasTable('promo_pricing_plans')) {
            return;
        }

        foreach ($plans as $tier => [$price, $order, $description, $features]) {
            DB::table('promo_pricing_plans')->where('tier', $tier)->update([
                'price_usd' => $price,
                'duration_days' => $days,
                'description' => $description,
                'features' => json_encode($features),
                'sort_order' => $order,
                'updated_at' => now(),
            ]);
        }

        // Only rename the plan if staff have not already given it their own name
        DB::table('promo_pricing_plans')->where('tier', 'paid')->where('name', $fromName)->update(['name' => $toName]);
    }
};
