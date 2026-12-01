<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Legacy enum omitted submitted/viewed/interview_scheduled/withdrawn.
        // A string preserves existing rows and supports the application's complete lifecycle.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE job_applications MODIFY status VARCHAR(32) NOT NULL DEFAULT 'submitted'");
        }
    }

    public function down(): void
    {
        // Do not truncate the expanded status values when rolling back code.
    }
};
