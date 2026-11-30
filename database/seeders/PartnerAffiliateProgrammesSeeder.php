<?php

namespace Database\Seeders;

use App\Models\AffiliateCategory;
use App\Models\BusinessAffiliateOffer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clive (Nov 2026): how each partner programme pays promoters.
 *
 * - Book Writting Ltd: 10% of every book sale made through the promoter link
 * - MGNIT LTD: 10% of every software sale (Invoice Maker, Customer Tracker)
 * - Car Services Ltd: one-off 10% when a promoter's link brings a new subscriber
 * - MGNIT GAMING LTD: shown as coming soon, subscription plan to be agreed
 *
 * Safe to run twice. Run once on the API host after the commission_basis migration:
 *   php artisan db:seed --class=PartnerAffiliateProgrammesSeeder --force
 */
class PartnerAffiliateProgrammesSeeder extends Seeder
{
    private const SITE = 'https://worldwideadverts.info';

    public function run(): void
    {
        if (! Schema::hasTable('business_affiliate_offers') || ! Schema::hasColumn('business_affiliate_offers', 'commission_basis')) {
            $this->command?->error('Run the commission_basis migration first.');

            return;
        }

        $this->setBasis('Book Writting Ltd', 'sale', 'Promote on book blogs, newsletters and social. Cookie 30 days. You earn 10% of every book sale made through your link.');
        $this->setBasis('Car Services Ltd', 'first_subscription', 'Share your link with garages, mechanics and drivers. When it brings a new paying subscriber you earn a one-off 10% of their first payment. Renewals do not pay again.');
        $this->setBasis('MGNIT GAMING LTD', 'coming_soon', 'Subscription programme for MGNIT Gaming is coming soon. Join as an affiliate to be told when it opens.');
        $this->setBasis('MGNIT LTD', 'sale', 'Promote MGNIT software and services. Cookie 30 days. You earn 10% of every sale made through your link.');

        $this->addMgnitSoftware();
    }

    private function setBasis(string $business, string $basis, string $join): void
    {
        $n = BusinessAffiliateOffer::query()
            ->where('business_name', $business)
            ->where('is_active', true)
            ->update(['commission_basis' => $basis, 'join_instructions' => $join]);

        $this->command?->info("{$business}: {$n} offer(s) set to {$basis}.");
    }

    private function addMgnitSoftware(): void
    {
        if (! Schema::hasTable('business_templates')) {
            return;
        }

        $template = BusinessAffiliateOffer::query()->where('business_name', 'MGNIT LTD')->first();
        $sellerId = $template?->user_id;
        if (! $sellerId) {
            $this->command?->warn('No MGNIT LTD offer found to copy the seller from; skipping software offers.');

            return;
        }

        $categoryId = (int) (AffiliateCategory::query()->whereIn('slug', ['software-saas', 'technology-gadgets'])
            ->orderByRaw("slug = 'software-saas' desc")->value('id') ?: $template->affiliate_category_id);

        $rows = DB::table('business_templates')
            ->where('seller_name', 'MGNIT LTD')
            ->where('status', 'active')
            ->get(['id', 'title', 'slug', 'price']);

        foreach ($rows as $row) {
            $title = 'Software: '.$row->title;
            $url = self::SITE.'/software/'.$row->slug;

            $values = [
                'user_id' => $sellerId,
                'affiliate_category_id' => $categoryId,
                'business_name' => 'MGNIT LTD',
                'tagline' => 'Promote this MGNIT software and earn 10% of every sale',
                'description' => "{$row->title} is sold on Worldwide Adverts Software.\n\nShare your link. When a visitor buys it within the cookie window you earn 10% of the sale.\n\nDestination: {$url}",
                'country' => 'United Kingdom',
                'commission_type' => 'percentage',
                'commission_rate' => 10,
                'commission_basis' => 'sale',
                'cookie_duration' => 30,
                'allowed_traffic_types' => ['social_media', 'email', 'blogging', 'influencer', 'ppc'],
                'restrictions' => 'No trademark bidding. Genuine traffic only. No incentivized spam.',
                'tracking_link' => $url,
                'website_url' => 'https://mgnit.co.uk',
                'business_email' => 'info@mgnit.co.uk',
                'join_instructions' => 'Promote MGNIT software. Cookie 30 days. You earn 10% of every sale made through your link.',
                'price' => (float) $row->price,
                'is_verified' => true,
                'status' => 'approved',
                'is_promoted' => true,
                'is_featured' => true,
                'is_sponsored' => false,
                'payment_status' => 'paid',
                'paid_at' => now(),
                'is_active' => true,
            ];

            $offer = BusinessAffiliateOffer::query()->where('product_service_title', $title)->first();
            if ($offer) {
                $offer->update($values);
            } else {
                $offer = BusinessAffiliateOffer::create($values + ['product_service_title' => $title]);
            }

            if (Schema::hasColumn('business_affiliate_offers', 'is_platform_offer')) {
                $offer->forceFill(['is_platform_offer' => true])->save();
            }
            $this->command?->info("MGNIT software offer ready: {$title} ({$url})");
        }
    }
}
