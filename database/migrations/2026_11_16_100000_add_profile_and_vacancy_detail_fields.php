<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_seekers')) {
            Schema::table('job_seekers', function (Blueprint $table) {
                if (! Schema::hasColumn('job_seekers', 'qualifications')) {
                    $table->text('qualifications')->nullable();
                }
                if (! Schema::hasColumn('job_seekers', 'preferred_work_locations')) {
                    $table->text('preferred_work_locations')->nullable();
                }
                if (! Schema::hasColumn('job_seekers', 'languages_spoken')) {
                    $table->string('languages_spoken', 255)->nullable();
                }
                if (! Schema::hasColumn('job_seekers', 'languages_written')) {
                    $table->string('languages_written', 255)->nullable();
                }
            });
        }

        if (Schema::hasTable('jobs')) {
            Schema::table('jobs', function (Blueprint $table) {
                if (! Schema::hasColumn('jobs', 'qualifications')) {
                    $table->text('qualifications')->nullable();
                }
                if (! Schema::hasColumn('jobs', 'preferred_language')) {
                    $table->string('preferred_language', 255)->nullable();
                }
                if (! Schema::hasColumn('jobs', 'work_mode')) {
                    $table->string('work_mode', 20)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['qualifications', 'preferred_work_locations', 'languages_spoken', 'languages_written'] as $c) {
            if (Schema::hasColumn('job_seekers', $c)) {
                Schema::table('job_seekers', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
        foreach (['qualifications', 'preferred_language', 'work_mode'] as $c) {
            if (Schema::hasColumn('jobs', $c)) {
                Schema::table('jobs', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
