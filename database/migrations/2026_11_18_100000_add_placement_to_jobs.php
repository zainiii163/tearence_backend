<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a vacancy shows: 'business_page' or 'vacancies'. NULL = older posts, shown in both places.
 * Boosted (featured) vacancies show in both places whatever this says.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jobs') && ! Schema::hasColumn('jobs', 'placement')) {
            Schema::table('jobs', function (Blueprint $table) {
                $table->string('placement', 20)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('jobs') && Schema::hasColumn('jobs', 'placement')) {
            Schema::table('jobs', function (Blueprint $table) {
                $table->dropColumn('placement');
            });
        }
    }
};
