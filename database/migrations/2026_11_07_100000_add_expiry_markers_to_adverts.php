<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** expired_at = switched off by the plan expiry job; renewed_at = member resubmitted it. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (config('advert_expiry.tables', []) as $rule) {
            $table = $rule['table'];
            if (! Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'expired_at')) {
                    $t->timestamp('expired_at')->nullable();
                }
                if (! Schema::hasColumn($table, 'renewed_at')) {
                    $t->timestamp('renewed_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (config('advert_expiry.tables', []) as $rule) {
            $table = $rule['table'];
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $t) use ($table) {
                    foreach (['expired_at', 'renewed_at'] as $col) {
                        if (Schema::hasColumn($table, $col)) {
                            $t->dropColumn($col);
                        }
                    }
                });
            }
        }
    }
};
