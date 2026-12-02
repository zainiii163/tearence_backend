<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_public_profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->primary();
            $table->string('display_name');
            $table->json('social_links');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_public_profiles');
    }
};
