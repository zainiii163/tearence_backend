<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds a real impression event to the existing listing analytics enum.
 * The column already stores raw IP/UA for its legacy consumers; this
 * migration only extends the allowed event types.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = DB::selectOne("SELECT COLUMN_TYPE t FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'listing_analytics'
            AND column_name = 'event_type'")->t ?? '';

        if ($type !== '' && ! str_contains($type, "'impression'")) {
            DB::statement("ALTER TABLE listing_analytics MODIFY event_type
                ENUM('view','click','favorite','share','contact','application','impression') NOT NULL");
        }
    }

    public function down(): void
    {
        // Preserve the measurements as views rather than deleting them.
        DB::table('listing_analytics')->where('event_type', 'impression')->update(['event_type' => 'view']);
        DB::statement("ALTER TABLE listing_analytics MODIFY event_type
            ENUM('view','click','favorite','share','contact','application') NOT NULL");
    }
};
