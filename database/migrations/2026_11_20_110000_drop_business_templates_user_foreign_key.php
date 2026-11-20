<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * business_templates.user_id holds the seller's customer_id (the logged-in member), not users.user_id.
 * The old foreign key to users stopped members and businesses from listing templates and software.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_templates')) {
            return;
        }

        try {
            Schema::table('business_templates', function (Blueprint $table) {
                $table->dropForeign('business_templates_user_id_foreign');
            });
        } catch (\Throwable $e) {
            // Already dropped
        }
    }

    public function down(): void
    {
        // Not restored: it would break listings again.
    }
};
