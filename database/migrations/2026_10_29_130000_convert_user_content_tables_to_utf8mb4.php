<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Blog posts failed to save with emoji ("Incorrect string value \xF0\x9F...") because these
 * older tables were utf8 (3-byte). Converts the tables people write free text into to utf8mb4.
 */
return new class extends Migration
{
    private const TABLES = [
        'blog', 'customer_business', 'customer_store', 'sponsored_adverts', 'featured_adverts',
        'affiliate_posts', 'listing', 'candidate_profiles', 'advertisement',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            try {
                DB::statement("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (\Throwable $e) {
                Log::warning("utf8mb4 conversion skipped for {$table}: ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
        // Not reverted: utf8mb4 holds everything utf8 did.
    }
};
