<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ServiceOrder::review() links a review to its order, but the table never had the column,
 * so opening a single order failed with a server error.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_reviews') && ! Schema::hasColumn('service_reviews', 'order_id')) {
            Schema::table('service_reviews', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('service_reviews', 'order_id')) {
            Schema::table('service_reviews', function (Blueprint $table) {
                $table->dropColumn('order_id');
            });
        }
    }
};
