<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Vehicles can be posted with a make or model that is not in the list ("Other" + typed name). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vehicles') && ! Schema::hasColumn('vehicles', 'custom_make')) {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->string('custom_make')->nullable()->after('make_id');
            });
        }

        if (Schema::hasTable('vehicle_makes') && ! DB::table('vehicle_makes')->where('slug', 'other')->exists()) {
            DB::table('vehicle_makes')->insert([
                'name' => 'Other', 'slug' => 'other', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('vehicles', 'custom_make')) {
            Schema::table('vehicles', function (Blueprint $table) {
                $table->dropColumn('custom_make');
            });
        }
    }
};
