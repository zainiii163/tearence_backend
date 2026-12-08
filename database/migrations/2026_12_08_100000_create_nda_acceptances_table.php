<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nda_acceptances')) {
            return;
        }

        Schema::create('nda_acceptances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->index();
            $table->string('advert_type', 30);
            $table->unsignedBigInteger('advert_id');
            $table->string('version', 20);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('accepted_at')->useCurrent();
            $table->unique(['customer_id', 'advert_type', 'advert_id', 'version'], 'nda_acceptance_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nda_acceptances');
    }
};
