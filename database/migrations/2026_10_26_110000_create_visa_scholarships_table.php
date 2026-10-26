<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visas & Scholarships (Clive, Oct 2026): members post opportunities that WWA approves
 * before they show; WWA admins post links straight from the admin panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('visa_scholarships')) {
            return;
        }

        Schema::create('visa_scholarships', function (Blueprint $table) {
            $table->id();
            // Null when a WWA admin posted it
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('kind', 20)->default('visa');
            $table->string('title');
            $table->string('country', 100)->nullable();
            $table->string('provider', 150)->nullable();
            $table->text('description')->nullable();
            $table->string('link_url', 500)->nullable();
            $table->date('deadline')->nullable();
            $table->string('image')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->text('rejection_reason')->nullable();
            $table->boolean('posted_by_admin')->default(false);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visa_scholarships');
    }
};
