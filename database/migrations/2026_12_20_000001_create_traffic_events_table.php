<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * First-party website traffic events.
 *
 * Privacy: no IP address or user agent is stored. The visitor hash is a
 * daily-rotating HMAC, and the session id is a random client value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('traffic_events')) {
            return;
        }

        Schema::create('traffic_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('event_id', 64)->unique();
            $table->string('session_id', 64);
            $table->string('visitor_hash', 64);
            $table->string('path', 512);
            $table->string('category', 64)->nullable();
            $table->string('referrer_host', 255)->nullable();
            $table->string('device_type', 20)->default('desktop');
            $table->string('browser', 40)->default('Other');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at', 'session_id'], 'traffic_events_created_session_idx');
            $table->index(['created_at', 'visitor_hash'], 'traffic_events_created_visitor_idx');
            $table->index(['created_at', 'path'], 'traffic_events_created_path_idx');
            $table->index(['created_at', 'category'], 'traffic_events_created_category_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_events');
    }
};
