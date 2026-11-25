<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_plans')) {
            return;
        }

        if (! Schema::hasColumn('subscription_plans', 'banner_posts')) {
            Schema::table('subscription_plans', function (Blueprint $table) {
                $table->unsignedTinyInteger('banner_posts')->default(0);
            });
        }

        // One banner advert a month on the lowest plan, one more on each tier up to the top
        foreach (['basic' => 1, 'standard' => 2, 'premium' => 3] as $slug => $banners) {
            DB::table('subscription_plans')->where('slug', $slug)->update(['banner_posts' => $banners]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subscription_plans') && Schema::hasColumn('subscription_plans', 'banner_posts')) {
            Schema::table('subscription_plans', function (Blueprint $table) {
                $table->dropColumn('banner_posts');
            });
        }
    }
};
