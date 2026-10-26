<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard advert analytics (Clive, Oct 2026): one row each time someone shares an advert,
 * so owners see shares next to likes, enquiries and sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('advert_shares')) {
            return;
        }

        Schema::create('advert_shares', function (Blueprint $table) {
            $table->id();
            $table->string('advert_type', 40);
            $table->string('advert_id', 64);
            $table->string('channel', 30)->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['advert_type', 'advert_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advert_shares');
    }
};
