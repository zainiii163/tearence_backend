<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Providers are paid through Stripe Connect (Express). Stores the connected account id
 * and whether Stripe says it can receive payouts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer')) {
            return;
        }

        Schema::table('customer', function (Blueprint $table) {
            if (! Schema::hasColumn('customer', 'stripe_account_id')) {
                $table->string('stripe_account_id', 64)->nullable();
            }
            if (! Schema::hasColumn('customer', 'stripe_payouts_enabled')) {
                $table->boolean('stripe_payouts_enabled')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('customer')) {
            return;
        }

        Schema::table('customer', function (Blueprint $table) {
            foreach (['stripe_account_id', 'stripe_payouts_enabled'] as $column) {
                if (Schema::hasColumn('customer', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
