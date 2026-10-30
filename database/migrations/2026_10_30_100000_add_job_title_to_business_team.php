<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Team members get a job title (Brand Manager, Instagram Manager...) next to their access level. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['staff_management', 'business_staff_invites'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'job_title')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('job_title', 60)->nullable();
                    $t->string('team', 40)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['staff_management', 'business_staff_invites'] as $table) {
            if (Schema::hasColumn($table, 'job_title')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['job_title', 'team']));
            }
        }
    }
};
