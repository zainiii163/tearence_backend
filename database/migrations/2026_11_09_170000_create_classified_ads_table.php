<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Classifieds: short written notices, with or without pictures, shown in small print. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('classified_ads')) {
            return;
        }

        Schema::create('classified_ads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->index();
            $table->string('title', 140);
            $table->text('body');
            $table->string('category', 30)->default('other')->index();
            $table->string('contact_name', 100);
            $table->string('contact_email', 150)->nullable();
            $table->string('contact_phone', 50)->nullable();
            $table->string('country', 100)->index();
            $table->string('city', 100)->nullable();
            $table->json('images')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->unsignedInteger('views_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('classified_ads');
    }
};
