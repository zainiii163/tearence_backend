<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traffic_events', function (Blueprint $table) {
            $table->string('platform', 20)->default('website');
            $table->index(['platform', 'created_at'], 'traffic_platform_created_idx');
        });
        Schema::table('platform_activity_events', function (Blueprint $table) {
            $table->unsignedBigInteger('login_log_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('platform_activity_events', function (Blueprint $table) {
            $table->dropUnique(['login_log_id']);
            $table->dropColumn('login_log_id');
        });
        Schema::table('traffic_events', function (Blueprint $table) {
            $table->dropIndex('traffic_platform_created_idx');
            $table->dropColumn('platform');
        });
    }
};
