<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three-tier membership (Clive, Oct 2026): Basic / Standard / Premium, monthly or yearly.
 * Monthly advert allowances are granted as promo credits so they work in the existing
 * posting checkouts; templates, calculators and marketing tools unlock per plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('subscription_plans', 'price_yearly')) {
                $table->decimal('price_yearly', 10, 2)->nullable()->after('price');
            }
            if (! Schema::hasColumn('subscription_plans', 'templates')) {
                $table->boolean('templates')->default(false);
            }
            if (! Schema::hasColumn('subscription_plans', 'calculators')) {
                $table->boolean('calculators')->default(false);
            }
            if (! Schema::hasColumn('subscription_plans', 'business_page_ads')) {
                $table->unsignedInteger('business_page_ads')->default(0);
            }
        });

        Schema::table('user_subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('user_subscriptions', 'billing_cycle')) {
                $table->string('billing_cycle', 10)->default('monthly');
            }
            if (! Schema::hasColumn('user_subscriptions', 'credits_granted_through')) {
                // Start of the latest monthly allowance period already granted
                $table->timestamp('credits_granted_through')->nullable();
            }
        });

        Schema::table('customer_promo_credits', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_promo_credits', 'user_subscription_id')) {
                $table->unsignedBigInteger('user_subscription_id')->nullable()->index();
            }
        });

        $now = now();
        $plans = [
            ['slug' => 'basic', 'name' => 'Basic', 'price' => 19.99, 'price_yearly' => 150, 'sort_order' => 1,
                'description' => 'Calculators, templates, 2 paid ads and 1 promoted ad every month.',
                'paid_posts' => 2, 'promoted_posts' => 1, 'featured_posts' => 0, 'sponsored_posts' => 0, 'marketing_toolkit' => false],
            ['slug' => 'standard', 'name' => 'Standard', 'price' => 29.99, 'price_yearly' => 200, 'sort_order' => 2,
                'description' => 'Everything in Basic plus marketing tools, 2 paid and 2 promoted ads every month.',
                'paid_posts' => 2, 'promoted_posts' => 2, 'featured_posts' => 0, 'sponsored_posts' => 0, 'marketing_toolkit' => true],
            ['slug' => 'premium', 'name' => 'Premium', 'price' => 39.99, 'price_yearly' => 250, 'sort_order' => 3,
                'description' => 'Everything in Standard plus 2 featured and 2 sponsored ads every month.',
                'paid_posts' => 2, 'promoted_posts' => 2, 'featured_posts' => 2, 'sponsored_posts' => 2, 'marketing_toolkit' => true],
        ];
        foreach ($plans as $plan) {
            DB::table('subscription_plans')->updateOrInsert(['slug' => $plan['slug']], $plan + [
                'currency' => 'USD',
                'duration_days' => 30,
                'support_included' => true,
                'templates' => true,
                'calculators' => true,
                'business_page_ads' => 4,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Earlier draft plans (never sold) are retired
        DB::table('subscription_plans')->whereIn('slug', ['plus', 'business'])->update(['is_active' => false, 'updated_at' => $now]);
    }

    public function down(): void
    {
        Schema::table('customer_promo_credits', function (Blueprint $table) {
            if (Schema::hasColumn('customer_promo_credits', 'user_subscription_id')) {
                $table->dropColumn('user_subscription_id');
            }
        });
        Schema::table('user_subscriptions', function (Blueprint $table) {
            foreach (['billing_cycle', 'credits_granted_through'] as $col) {
                if (Schema::hasColumn('user_subscriptions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('subscription_plans', function (Blueprint $table) {
            foreach (['price_yearly', 'templates', 'calculators', 'business_page_ads'] as $col) {
                if (Schema::hasColumn('subscription_plans', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
