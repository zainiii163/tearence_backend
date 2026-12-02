<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE featured_adverts MODIFY upsell_tier VARCHAR(32) NOT NULL DEFAULT 'promoted'");
        }
    }

    public function down(): void
    { /* Preserve paid-tier records on code rollback. */
    }
};
