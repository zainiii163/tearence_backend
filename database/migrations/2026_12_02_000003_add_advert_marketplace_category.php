<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('featured_adverts', fn (Blueprint $table) => $table->string('marketplace_category', 60)->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('featured_adverts', fn (Blueprint $table) => $table->dropColumn('marketplace_category'));
    }
};
