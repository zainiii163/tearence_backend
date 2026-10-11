<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Social Hub pages (Clive, Oct 2026): next to member groups, owners run pages for a business,
 * a person, a cause or a charity. Only the owner posts; everyone can follow, like and review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communities', function (Blueprint $table) {
            if (! Schema::hasColumn('communities', 'kind')) {
                // group | page
                $table->string('kind', 10)->default('group')->index();
            }
            if (! Schema::hasColumn('communities', 'page_type')) {
                // business | person | cause | charity
                $table->string('page_type', 20)->nullable()->index();
            }
            if (! Schema::hasColumn('communities', 'cta_label')) {
                $table->string('cta_label', 60)->nullable();
            }
            if (! Schema::hasColumn('communities', 'cta_url')) {
                $table->string('cta_url', 500)->nullable();
            }
        });

        // Business-linked communities were already acting as company pages
        if (Schema::hasColumn('communities', 'business_id')) {
            DB::table('communities')
                ->whereNotNull('business_id')
                ->update(['kind' => 'page', 'page_type' => 'business']);

            DB::table('communities')
                ->whereNotNull('business_id')
                ->where('name', 'like', '% — updates')
                ->update(['name' => DB::raw("TRIM(TRAILING ' — updates' FROM name)")]);
        }
    }

    public function down(): void
    {
        Schema::table('communities', function (Blueprint $table) {
            foreach (['kind', 'page_type', 'cta_label', 'cta_url'] as $column) {
                if (Schema::hasColumn('communities', $column)) {
                    if (in_array($column, ['kind', 'page_type'], true)) {
                        $table->dropIndex([$column]);
                    }
                    $table->dropColumn($column);
                }
            }
        });
    }
};
