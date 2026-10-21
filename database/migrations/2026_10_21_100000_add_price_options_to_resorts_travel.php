<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business-set price options on travel listings (B&B rooms, tour tickets, transfers)
 * and the chosen option / party size on each booking request.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('resorts_travel_adverts') && ! Schema::hasColumn('resorts_travel_adverts', 'price_options')) {
            Schema::table('resorts_travel_adverts', function (Blueprint $table) {
                $table->json('price_options')->nullable()->after('price_per_service');
            });
        }

        if (Schema::hasTable('travel_bookings') && ! Schema::hasColumn('travel_bookings', 'option_key')) {
            Schema::table('travel_bookings', function (Blueprint $table) {
                $table->string('option_key', 64)->nullable()->after('special_requests');
                $table->string('option_label')->nullable()->after('option_key');
                $table->string('price_unit', 20)->nullable()->after('option_label');
                $table->unsignedInteger('quantity')->default(1)->after('price_unit');
                $table->unsignedInteger('adults')->nullable()->after('quantity');
                $table->unsignedInteger('children')->default(0)->after('adults');
                $table->unsignedInteger('nights')->nullable()->after('children');
                $table->text('owner_note')->nullable()->after('status');
                $table->timestamp('responded_at')->nullable()->after('owner_note');
                $table->index(['advert_id', 'status', 'start_date']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('travel_bookings', 'option_key')) {
            Schema::table('travel_bookings', function (Blueprint $table) {
                $table->dropIndex(['advert_id', 'status', 'start_date']);
                $table->dropColumn(['option_key', 'option_label', 'price_unit', 'quantity', 'adults', 'children', 'nights', 'owner_note', 'responded_at']);
            });
        }

        if (Schema::hasColumn('resorts_travel_adverts', 'price_options')) {
            Schema::table('resorts_travel_adverts', function (Blueprint $table) {
                $table->dropColumn('price_options');
            });
        }
    }
};
