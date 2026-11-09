<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Banner adverts are paid, then checked by us before they show on the site. paid_at records the payment. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('banner_ads') && ! Schema::hasColumn('banner_ads', 'paid_at')) {
            Schema::table('banner_ads', function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable()->after('promotion_price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('banner_ads', 'paid_at')) {
            Schema::table('banner_ads', function (Blueprint $table) {
                $table->dropColumn('paid_at');
            });
        }
    }
};
