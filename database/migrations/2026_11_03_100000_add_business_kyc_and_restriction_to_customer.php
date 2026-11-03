<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer', function (Blueprint $table) {
            if (! Schema::hasColumn('customer', 'business_kyc_deadline_at')) {
                $table->timestamp('business_kyc_deadline_at')->nullable();
            }
            if (! Schema::hasColumn('customer', 'business_kyc_reverted_at')) {
                $table->timestamp('business_kyc_reverted_at')->nullable();
            }
            if (! Schema::hasColumn('customer', 'is_restricted')) {
                $table->boolean('is_restricted')->default(false);
            }
            if (! Schema::hasColumn('customer', 'restricted_reason')) {
                $table->string('restricted_reason', 500)->nullable();
            }
        });

        // Existing businesses get 3 months from the day this goes live.
        $deadline = now()->addMonths(3);
        $ownerIds = Schema::hasTable('customer_business')
            ? DB::table('customer_business')->pluck('customer_id')->all()
            : [];

        DB::table('customer')
            ->whereNull('business_kyc_deadline_at')
            ->where(function ($q) use ($ownerIds) {
                $q->where('user_type', 'business');
                if ($ownerIds) {
                    $q->orWhereIn('customer_id', $ownerIds);
                }
            })
            ->update(['business_kyc_deadline_at' => $deadline]);
    }

    public function down(): void
    {
        Schema::table('customer', function (Blueprint $table) {
            foreach (['business_kyc_deadline_at', 'business_kyc_reverted_at', 'is_restricted', 'restricted_reason'] as $col) {
                if (Schema::hasColumn('customer', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
