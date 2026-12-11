<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Social Hub member following another member (users.user_id on both sides).
     * Separate from friendships: following is one-way and needs no approval.
     */
    public function up()
    {
        if (Schema::hasTable('user_follows')) {
            return;
        }

        Schema::create('user_follows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('follower_id');
            $table->unsignedBigInteger('followed_id');
            $table->timestamps();

            $table->unique(['follower_id', 'followed_id']);
            $table->index('followed_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('user_follows');
    }
};
