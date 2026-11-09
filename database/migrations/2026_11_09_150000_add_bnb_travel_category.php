<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The posting form offers B&B, so the public Resorts & Travel page needs a B&B category too. */
return new class extends Migration
{
    public function up(): void
    {
        $table = (new \App\Models\ResortsTravelCategory())->getTable();
        if (! Schema::hasTable($table) || DB::table($table)->where('slug', 'bnb-guest-houses')->exists()) {
            return;
        }

        DB::table($table)->insert([
            'name' => 'B&Bs & Guest Houses',
            'slug' => 'bnb-guest-houses',
            'type' => 'accommodation',
            'description' => 'Bed and breakfasts, guest houses and lodges',
            'icon' => 'bed',
            'is_active' => true,
            'sort_order' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $table = (new \App\Models\ResortsTravelCategory())->getTable();
        if (Schema::hasTable($table)) {
            DB::table($table)->where('slug', 'bnb-guest-houses')->delete();
        }
    }
};
