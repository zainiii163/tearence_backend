<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Affiliate programme membership: promoters join once from their dashboard (with their social
 * media pages), WWA approves them, then they can apply to promote offers.
 * Also flags WWA-group offers, which approved members can promote without a per-offer application.
 */
return new class extends Migration
{
    private const WWA_OWNER_EMAILS = [
        'worldwideadverts@gmail.com',
        'marketplace@worldwideadverts.info',
        'admin@worldwideadverts.info',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('affiliate_memberships')) {
            Schema::create('affiliate_memberships', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('customer_id')->unique();
                // pending | approved | rejected | suspended
                $table->string('status', 20)->default('pending')->index();
                $table->json('social_media_links')->nullable();
                $table->text('audience_description')->nullable();
                $table->json('promotion_methods')->nullable();
                $table->string('website_url', 500)->nullable();
                $table->unsignedInteger('estimated_monthly_audience')->nullable();
                $table->string('country', 100)->nullable();
                $table->text('rejection_reason')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('business_affiliate_offers') && ! Schema::hasColumn('business_affiliate_offers', 'is_platform_offer')) {
            Schema::table('business_affiliate_offers', function (Blueprint $table) {
                $table->boolean('is_platform_offer')->default(false)->index();
            });

            $wwaUserIds = Schema::hasTable('users')
                ? DB::table('users')->whereIn('email', self::WWA_OWNER_EMAILS)->pluck('user_id')->all()
                : [];

            DB::table('business_affiliate_offers')
                ->where(function ($q) use ($wwaUserIds) {
                    $q->where('business_email', 'like', '%@worldwideadverts.info');
                    if ($wwaUserIds) {
                        $q->orWhereIn('user_id', $wwaUserIds);
                    }
                })
                ->update(['is_platform_offer' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_affiliate_offers', 'is_platform_offer')) {
            Schema::table('business_affiliate_offers', function (Blueprint $table) {
                $table->dropIndex(['is_platform_offer']);
                $table->dropColumn('is_platform_offer');
            });
        }
        Schema::dropIfExists('affiliate_memberships');
    }
};
