<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clive (Nov 2026): existing vacancies should not show a salary; they say it is
 * to be discussed with the right candidate. Employers can still enter a figure on new posts.
 */
return new class extends Migration
{
    private const TEXT = 'To be discussed with the right candidate';

    public function up(): void
    {
        foreach (['jobs', 'job_listings'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'salary_range')) {
                continue;
            }
            $update = ['salary_range' => self::TEXT];
            foreach (['salary_min', 'salary_max'] as $col) {
                if (Schema::hasColumn($table, $col)) {
                    $update[$col] = null;
                }
            }
            DB::table($table)->update($update);
        }
    }

    public function down(): void
    {
        // The earlier salary figures are not kept.
    }
};
