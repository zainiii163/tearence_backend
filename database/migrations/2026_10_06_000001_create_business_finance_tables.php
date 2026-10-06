<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard finances: manual income/expense entries, monthly advert budget,
 * and sale / resale tracking on property and vehicle listings.
 */
return new class extends Migration
{
    private const STOCK_TABLES = ['properties', 'vehicles'];

    public function up(): void
    {
        if (! Schema::hasTable('business_finance_entries')) {
            Schema::create('business_finance_entries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->index();
                $table->string('category_key', 64)->nullable()->index();
                // income | expense | ad_spend | purchase
                $table->string('entry_type', 32)->index();
                $table->string('group', 100)->nullable();
                $table->string('label');
                $table->decimal('amount', 14, 2);
                $table->string('currency', 3)->default('USD');
                $table->date('occurred_on')->index();
                $table->string('listing_type', 32)->nullable();
                $table->unsignedBigInteger('listing_id')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('business_ad_budgets')) {
            Schema::create('business_ad_budgets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id');
                $table->string('category_key', 64)->default('general');
                $table->decimal('monthly_amount', 14, 2)->default(0);
                $table->string('currency', 3)->default('USD');
                $table->timestamps();
                $table->unique(['customer_id', 'category_key']);
            });
        }

        foreach (self::STOCK_TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                // available | under_offer | sold | let
                if (! Schema::hasColumn($tableName, 'sale_status')) {
                    $table->string('sale_status', 20)->default('available')->index();
                }
                if (! Schema::hasColumn($tableName, 'sold_price')) {
                    $table->decimal('sold_price', 15, 2)->nullable();
                }
                if (! Schema::hasColumn($tableName, 'sold_at')) {
                    $table->date('sold_at')->nullable();
                }
                if (! Schema::hasColumn($tableName, 'acquired_for_resale')) {
                    $table->boolean('acquired_for_resale')->default(false);
                }
                if (! Schema::hasColumn($tableName, 'purchase_price')) {
                    $table->decimal('purchase_price', 15, 2)->nullable();
                }
                if (! Schema::hasColumn($tableName, 'purchased_at')) {
                    $table->date('purchased_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::STOCK_TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            $columns = array_values(array_filter(
                ['sale_status', 'sold_price', 'sold_at', 'acquired_for_resale', 'purchase_price', 'purchased_at'],
                fn ($column) => Schema::hasColumn($tableName, $column)
            ));
            if ($columns) {
                Schema::table($tableName, function (Blueprint $table) use ($columns) {
                    if (in_array('sale_status', $columns, true)) {
                        $table->dropIndex(['sale_status']);
                    }
                    $table->dropColumn($columns);
                });
            }
        }

        Schema::dropIfExists('business_ad_budgets');
        Schema::dropIfExists('business_finance_entries');
    }
};
