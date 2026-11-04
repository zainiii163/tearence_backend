<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How many adverts a subscriber may post per month: Basic 4, Standard 6, Premium 8. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('subscription_plans', 'monthly_posts')) {
            Schema::table('subscription_plans', function (Blueprint $table) {
                $table->unsignedInteger('monthly_posts')->nullable();
            });
        }
        foreach (['basic' => 4, 'standard' => 6, 'premium' => 8] as $slug => $n) {
            DB::table('subscription_plans')->where('slug', $slug)->update(['monthly_posts' => $n]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('subscription_plans', 'monthly_posts')) {
            Schema::table('subscription_plans', fn (Blueprint $t) => $t->dropColumn('monthly_posts'));
        }
    }
};
