<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('help_messages', 'category')) {
            Schema::table('help_messages', function (Blueprint $table) {
                $table->string('category', 30)->nullable()->after('type');
                $table->string('priority', 10)->default('normal')->after('category');
            });
        }

        if (! Schema::hasTable('help_message_replies')) {
            Schema::create('help_message_replies', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('help_message_id')->index();
                $table->string('sender', 10); // admin | member
                $table->text('body');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('help_message_replies');
        if (Schema::hasColumn('help_messages', 'category')) {
            Schema::table('help_messages', fn (Blueprint $t) => $t->dropColumn(['category', 'priority']));
        }
    }
};
