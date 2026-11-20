<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WWA holds the seller's share of a sale until the buyer confirms receipt
 * (or the review window passes). Clive, Nov 2026.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketplace_holds')) {
            return;
        }

        Schema::create('marketplace_holds', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('buyer_id')->nullable()->index();
            $table->unsignedBigInteger('seller_id')->nullable()->index();
            $table->string('title')->nullable();
            $table->decimal('seller_amount', 12, 2)->default(0);
            $table->string('status', 20)->default('held')->index(); // held, released, disputed, refunded
            $table->timestamp('release_at')->nullable()->index();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('disputed_at')->nullable();
            $table->text('dispute_reason')->nullable();
            $table->timestamps();
            $table->unique(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_holds');
    }
};
