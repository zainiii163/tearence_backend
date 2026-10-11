<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social Hub: users can like a community / group page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('community_likes')) {
            return;
        }

        Schema::create('community_likes', function (Blueprint $table) {
            $table->id();
            $table->char('community_id', 36)->index();
            $table->unsignedInteger('user_id')->index();
            $table->timestamps();
            $table->unique(['community_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_likes');
    }
};
