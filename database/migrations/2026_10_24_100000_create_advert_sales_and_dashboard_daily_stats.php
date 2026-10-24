<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard performance (Clive, Oct 2026):
 * - advert_sales: an owner marks any advert as sold with the price it went for ("sold a bag for £10").
 * - dashboard_daily_stats: one row per customer per day with their running totals, so the
 *   weekly views chart shows real day-by-day views (today's total minus yesterday's).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('advert_sales')) {
            Schema::create('advert_sales', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->index();
                $table->string('advert_type', 40);
                $table->string('advert_id', 64);
                $table->string('title')->nullable();
                $table->decimal('price', 12, 2)->default(0);
                $table->string('currency', 3)->default('GBP');
                $table->timestamp('sold_at')->nullable();
                // Listing was live when marked sold, so undo can switch it back on
                $table->boolean('was_active')->default(false);
                $table->timestamps();
                $table->unique(['advert_type', 'advert_id']);
            });
        }

        if (! Schema::hasTable('dashboard_daily_stats')) {
            Schema::create('dashboard_daily_stats', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id');
                $table->date('date');
                $table->unsignedBigInteger('views')->default(0);
                $table->unsignedBigInteger('saves')->default(0);
                $table->unsignedBigInteger('enquiries')->default(0);
                $table->unsignedBigInteger('clicks')->default(0);
                $table->unsignedInteger('active_adverts')->default(0);
                $table->timestamps();
                $table->unique(['customer_id', 'date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_daily_stats');
        Schema::dropIfExists('advert_sales');
    }
};
