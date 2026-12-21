<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Privacy-minimised platform activity ledger used by the Super Admin
 * troubleshooting and analytics workspaces.
 *
 * No raw IP address, user agent, password, OTP, token, message body or payment
 * credential is stored. Location is approximate city/country only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('platform_activity_events')) {
            return;
        }

        Schema::create('platform_activity_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('event_id')->unique();
            $table->string('event_type', 64);
            $table->string('category', 40)->default('other');
            $table->string('actor_type', 20)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_email', 191)->nullable();
            $table->string('platform', 20)->default('website');
            $table->string('source', 40)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('country', 80)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('device_type', 20)->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('http_method', 10)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('error_summary', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at', 'event_type'], 'pae_created_type_idx');
            $table->index(['category', 'created_at'], 'pae_category_created_idx');
            $table->index(['actor_type', 'actor_id', 'created_at'], 'pae_actor_created_idx');
            $table->index(['actor_email', 'created_at'], 'pae_email_created_idx');
            $table->index(['correlation_id'], 'pae_correlation_idx');
            $table->index(['platform', 'created_at'], 'pae_platform_created_idx');
            $table->index(['http_status', 'created_at'], 'pae_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_activity_events');
    }
};
