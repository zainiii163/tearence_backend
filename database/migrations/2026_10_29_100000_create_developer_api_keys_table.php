<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Developer API keys (Clive, Oct 2026): members sign in on the Developer page and
 * create keys to post adverts, post to the Social Hub and fetch templates from their apps.
 * Only a SHA-256 hash of each key is stored; the full key is shown once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('developer_api_keys')) {
            return;
        }

        Schema::create('developer_api_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->index();
            $table->string('name', 80);
            $table->string('key_prefix', 16);
            $table->string('last_four', 4);
            $table->char('key_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_api_keys');
    }
};
