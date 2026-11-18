<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free adverts that live only on the owner's business page (6 free per business).
 * Boosting one (paying for a promotion tier) clears this flag and makes it a normal promoted advert.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('promoted_adverts') && ! Schema::hasColumn('promoted_adverts', 'page_only')) {
            Schema::table('promoted_adverts', function (Blueprint $table) {
                $table->boolean('page_only')->default(false)->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('promoted_adverts') && Schema::hasColumn('promoted_adverts', 'page_only')) {
            Schema::table('promoted_adverts', function (Blueprint $table) {
                $table->dropColumn('page_only');
            });
        }
    }
};
