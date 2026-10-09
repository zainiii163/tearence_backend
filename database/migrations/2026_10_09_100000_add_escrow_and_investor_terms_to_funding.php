<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Funding escrow (WWA holds backers' money until the target is reached and an
 * admin releases it) plus the "what backers get" terms shown on the project page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_projects', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_projects', 'equity_offered_percent')) {
                $table->decimal('equity_offered_percent', 5, 2)->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'pre_money_valuation')) {
                $table->decimal('pre_money_valuation', 14, 2)->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'share_price')) {
                $table->decimal('share_price', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'investor_returns')) {
                $table->text('investor_returns')->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'funds_status')) {
                // collecting -> target_reached -> released | refunded
                $table->string('funds_status', 20)->default('collecting')->index();
            }
            if (! Schema::hasColumn('funding_projects', 'funds_released_amount')) {
                $table->decimal('funds_released_amount', 14, 2)->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'funds_released_at')) {
                $table->timestamp('funds_released_at')->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'funds_released_by')) {
                $table->string('funds_released_by')->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'payout_reference')) {
                $table->string('payout_reference')->nullable();
            }
            if (! Schema::hasColumn('funding_projects', 'funds_admin_notes')) {
                $table->text('funds_admin_notes')->nullable();
            }
        });

        Schema::table('funding_pledges', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_pledges', 'escrow_status')) {
                // held (paid, WWA holds it) -> released (paid to creator) | refunded
                $table->string('escrow_status', 20)->nullable()->index();
            }
            if (! Schema::hasColumn('funding_pledges', 'escrow_released_at')) {
                $table->timestamp('escrow_released_at')->nullable();
            }
            if (! Schema::hasColumn('funding_pledges', 'refunded_at')) {
                $table->timestamp('refunded_at')->nullable();
            }
        });

        // Paid pledges already on file are money WWA is holding.
        DB::table('funding_pledges')
            ->where('status', 'completed')
            ->whereNull('escrow_status')
            ->update(['escrow_status' => 'held']);
    }

    public function down(): void
    {
        Schema::table('funding_pledges', function (Blueprint $table) {
            foreach (['escrow_status', 'escrow_released_at', 'refunded_at'] as $col) {
                if (Schema::hasColumn('funding_pledges', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('funding_projects', function (Blueprint $table) {
            foreach ([
                'equity_offered_percent', 'pre_money_valuation', 'share_price', 'investor_returns',
                'funds_status', 'funds_released_amount', 'funds_released_at', 'funds_released_by',
                'payout_reference', 'funds_admin_notes',
            ] as $col) {
                if (Schema::hasColumn('funding_projects', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
