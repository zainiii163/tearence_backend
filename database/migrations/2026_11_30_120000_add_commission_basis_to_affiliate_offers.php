<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an affiliate offer pays (Clive, Nov 2026):
 *  - sale: commission on every sale made through the promoter link
 *  - first_subscription: one-off commission on a new subscriber's first payment
 *  - coming_soon: listed for promoters to see, not open for sales yet
 * affiliate_hop_conversions.customer_ref lets a one-off offer pay once per subscriber.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_affiliate_offers') && ! Schema::hasColumn('business_affiliate_offers', 'commission_basis')) {
            Schema::table('business_affiliate_offers', function (Blueprint $table) {
                $table->string('commission_basis', 30)->default('sale');
            });
        }

        if (Schema::hasTable('affiliate_hop_conversions') && ! Schema::hasColumn('affiliate_hop_conversions', 'customer_ref')) {
            Schema::table('affiliate_hop_conversions', function (Blueprint $table) {
                $table->string('customer_ref', 120)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_affiliate_offers', 'commission_basis')) {
            Schema::table('business_affiliate_offers', function (Blueprint $table) {
                $table->dropColumn('commission_basis');
            });
        }
        if (Schema::hasColumn('affiliate_hop_conversions', 'customer_ref')) {
            Schema::table('affiliate_hop_conversions', function (Blueprint $table) {
                $table->dropIndex(['customer_ref']);
                $table->dropColumn('customer_ref');
            });
        }
    }
};
