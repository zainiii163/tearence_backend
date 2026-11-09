<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Buy & Sell adverts can be for sale, for swap or a give away. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('buysell_adverts')) {
            return;
        }

        Schema::table('buysell_adverts', function (Blueprint $table) {
            if (! Schema::hasColumn('buysell_adverts', 'item_type')) {
                $table->string('item_type', 20)->default('for_sale')->index();
            }
            if (! Schema::hasColumn('buysell_adverts', 'swap_for')) {
                $table->string('swap_for', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('buysell_adverts', function (Blueprint $table) {
            foreach (['item_type', 'swap_for'] as $column) {
                if (Schema::hasColumn('buysell_adverts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
