<?php

namespace App\Services;

use App\Models;
use App\Support\PaidAdvertOrder;
use App\Support\PublicAdvertVisibility;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Public advert pool for detail placements and Social Hub rotation. */
class AdvertPlacementService
{
    private const SOURCES = [
        [Models\Vehicle::class, 'vehicles', '/vehicles/', 'Vehicles'],
        [Models\Property::class, 'property', '/property/', 'Property'],
        [Models\BuySellAdvert::class, 'buy_sell', '/item/', 'Buy & Sell'],
        [Models\EventsVenuesAdvert::class, 'events', '/events-venues/', 'Events & Venues'],
        [Models\Service::class, 'services', '/services/', 'Services'],
        [Models\ResortsTravel::class, 'resorts_travel', '/resorts-travel/', 'Travel'],
        [Models\ImagesAdvert::class, 'images', '/images/', 'Images'],
        [Models\BusinessTemplate::class, 'software', '/software/', 'Software'],
        [Models\CustomerStore::class, 'stores', '/store/', 'Stores'],
        [Models\BusinessAffiliateOffer::class, 'affiliates', '/affiliates/offer/', 'Affiliates'],
        [Models\Book::class, 'books', '/books/', 'Books'],
        [Models\Job::class, 'jobs', '/jobs/', 'Jobs'],
        [Models\JobSeeker::class, 'job_seekers', '/jobs/seekers/', 'Job seekers'],
        [Models\FundingProject::class, 'funding', '/funding/project/', 'Funding'],
        [Models\Donation::class, 'donations', '/donations/', 'Donations'],
        [Models\FeaturedAdvert::class, 'featured', '/featured-adverts/', 'Featured'],
        [Models\PromotedAdvert::class, 'promoted', '/promoted-adverts/', 'Promoted'],
        [Models\SponsoredAdvert::class, 'sponsored', '/sponsored-adverts/', 'Sponsored'],
    ];

    public function pool(string $seed = '', string $vertical = ''): Collection
    {
        $rows = collect();
        foreach (self::SOURCES as [$class, $source, $prefix, $label]) {
            $query = $class::query();
            PublicAdvertVisibility::apply($query);
            if (method_exists($class, 'scopeActive')) {
                $query->active();
            } elseif ($source === 'stores') {
                $query->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'));
            } else {
                $query->where('is_active', true)->where('status', 'active');
            }
            if ($source === 'images') $query->verified();
            if ($source === 'software') $query->where('vertical', 'software');
            if (! in_array($source, ['sponsored', 'featured', 'promoted'], true)) {
                $query->whereRaw(PaidAdvertOrder::condition($query));
            }
            if ($source === 'promoted') {
                $query->where('page_only', false);
            }
            if ($class === Models\SponsoredAdvert::class) {
                $query->withActivePromotion();
            }
            if ($class === Models\PromotedAdvert::class) {
                $query->where(fn ($q) => $q->whereNull('promotion_end')->orWhere('promotion_end', '>', now()));
            }
            // Bound each source, then rotate a stable session-specific mix.
            foreach ($query->latest()->limit(60)->get() as $ad) {
                $tier = $this->tier($ad, $source);
                $id = $ad->getKey();
                $hrefId = in_array($source, ['buy_sell', 'funding', 'featured', 'affiliates', 'software', 'job_seekers'], true) ? $id : ($ad->slug ?: $id);
                $image = $ad->main_image ?? $ad->cover_image ?? $ad->profile_photo ?? $ad->preview_image ?? $ad->store_logo ?? $ad->product_image;
                if (! $image) {
                    $images = $ad->images;
                    if (is_string($images)) {
                        $images = json_decode($images, true);
                    }
                    $image = is_array($images) ? ($images[0] ?? null) : null;
                }
                $rows->push([
                    'id' => $source.':'.$id, 'source' => $source, 'source_id' => $id,
                    'title' => $ad->title ?? $ad->desired_role ?? $ad->store_name ?? $ad->product_name, 'description' => Str::limit(strip_tags($ad->description ?? $ad->bio ?? ''), 160),
                    'href' => $prefix.$hrefId, 'image' => $image, 'main_image' => $image,
                    'price' => $ad->price, 'currency' => $ad->currency ?? 'USD',
                    'country' => $ad->country, 'city' => $ad->city, 'category_name' => $label,
                    'marketplace_category' => $ad->marketplace_category,
                    'source_label' => $label, 'badge' => ucfirst($tier), 'created_at' => $ad->created_at,
                ]);
            }
        }

        return $rows->unique('id')->sortBy(fn ($r) => ($vertical !== '' && $r['source'] === $vertical ? '0' : '1').hash('sha256', $seed.$r['id']))->values();
    }

    private function tier($ad, string $source): string
    {
        if ($source === 'featured' && in_array($ad->upsell_tier, ['paid', 'sponsored', 'featured', 'promoted'], true)) return $ad->upsell_tier;
        if (in_array($source, ['sponsored', 'featured', 'promoted'], true)) {
            return $source;
        }
        foreach (['sponsored', 'featured', 'promoted'] as $type) {
            if ($ad->{'is_'.$type} && (! $ad->{$type.'_until'} || \Carbon\Carbon::parse($ad->{$type.'_until'})->isFuture())) {
                return $type;
            }
        }
        foreach (['advert_type', 'promotion_type', 'promotion_tier', 'upsell_tier'] as $field) {
            if (in_array($ad->$field, ['sponsored', 'featured', 'promoted'], true)) {
                return $ad->$field;
            }
        }

        return 'paid';
    }
}
