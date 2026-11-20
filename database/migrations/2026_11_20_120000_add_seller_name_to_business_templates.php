<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_templates') && ! Schema::hasColumn('business_templates', 'seller_name')) {
            Schema::table('business_templates', function (Blueprint $table) {
                $table->string('seller_name')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_templates', 'seller_name')) {
            Schema::table('business_templates', function (Blueprint $table) {
                $table->dropColumn('seller_name');
            });
        }
    }
};
