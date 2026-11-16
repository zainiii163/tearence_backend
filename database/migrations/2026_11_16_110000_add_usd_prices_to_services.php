<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Providers quote a local price and a USD price (Clive, Nov 2026). Checkout always
 * charges the USD amount; the local amount is shown for reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('services') && ! Schema::hasColumn('services', 'starting_price_usd')) {
            Schema::table('services', function (Blueprint $table) {
                $table->decimal('starting_price_usd', 12, 2)->nullable()->after('currency');
            });
        }

        if (Schema::hasTable('service_packages') && ! Schema::hasColumn('service_packages', 'price_usd')) {
            Schema::table('service_packages', function (Blueprint $table) {
                $table->decimal('price_usd', 12, 2)->nullable()->after('currency');
            });
        }

        if (Schema::hasTable('service_orders')) {
            Schema::table('service_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('service_orders', 'local_price')) {
                    $table->decimal('local_price', 12, 2)->nullable();
                }
                if (! Schema::hasColumn('service_orders', 'local_currency')) {
                    $table->string('local_currency', 3)->nullable();
                }
                // Provider marked the work delivered; the buyer confirms (or it auto-releases).
                if (! Schema::hasColumn('service_orders', 'delivered_at')) {
                    $table->timestamp('delivered_at')->nullable();
                }
            });
        }

        // Existing USD listings already have their USD price.
        if (Schema::hasColumn('services', 'starting_price_usd')) {
            DB::table('services')->where('currency', 'USD')->whereNull('starting_price_usd')
                ->update(['starting_price_usd' => DB::raw('starting_price')]);
        }
        if (Schema::hasColumn('service_packages', 'price_usd')) {
            DB::table('service_packages')->where('currency', 'USD')->whereNull('price_usd')
                ->update(['price_usd' => DB::raw('price')]);
        }
    }

    public function down(): void
    {
        foreach ([['services', ['starting_price_usd']], ['service_packages', ['price_usd']], ['service_orders', ['local_price', 'local_currency', 'delivered_at']]] as [$table, $cols]) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $t) use ($table, $cols) {
                    foreach ($cols as $c) {
                        if (Schema::hasColumn($table, $c)) {
                            $t->dropColumn($c);
                        }
                    }
                });
            }
        }
    }
};
