<?php

namespace App\Services;

use App\Helpers\CommunityAuthHelper;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * "Likes" in the dashboard account menu: adverts the user saved in each category plus
 * Social Hub pages / groups they liked and posts they saved.
 *
 * Advert saves are keyed by customer_id; Social Hub saves and likes by users.user_id.
 */
class UserLikesService
{
    public const GROUP_LABELS = [
        'adverts' => 'Adverts',
        'property' => 'Property',
        'jobs' => 'Jobs',
        'events' => 'Events & venues',
        'pages' => 'Pages & groups',
        'posts' => 'Posts',
    ];

    private const PER_SOURCE = 200;

    public function forCustomer(Customer $customer): array
    {
        $customerId = (int) $customer->customer_id;
        $usersUserId = CommunityAuthHelper::usersUserId($customer, false);

        $sources = [
            fn () => $this->buySell($customerId),
            fn () => $this->legacyListings($customerId),
            fn () => $this->properties($customerId),
            fn () => $this->jobs($customerId),
            fn () => $this->events($customerId),
            fn () => $usersUserId ? $this->communities($usersUserId) : [],
            fn () => $usersUserId ? $this->posts($usersUserId) : [],
        ];

        $items = [];
        foreach ($sources as $source) {
            try {
                array_push($items, ...$source());
            } catch (\Throwable $e) {
                // One broken source (missing table / column on an older install) must not hide the rest
                Log::warning('Likes source failed', ['error' => $e->getMessage()]);
            }
        }

        usort($items, fn ($a, $b) => strcmp((string) $b['saved_at'], (string) $a['saved_at']));

        return ['items' => $items, 'total' => count($items), 'group_labels' => self::GROUP_LABELS];
    }

    private function buySell(int $customerId): array
    {
        if (! Schema::hasTable('buysell_saved_adverts')) {
            return [];
        }

        return DB::table('buysell_saved_adverts as s')
            ->join('buysell_adverts as a', 'a.id', '=', 's.advert_id')
            ->where('s.user_id', $customerId)
            ->whereNull('a.deleted_at')
            ->orderByDesc('s.created_at')
            ->limit(self::PER_SOURCE)
            ->get(['a.id', 'a.title', 'a.images', 'a.price', 'a.currency', 'a.city', 's.created_at as saved_at'])
            ->map(fn ($r) => $this->row('buy-sell', $r->id, 'adverts', 'Buy & Sell', $r->title, $this->firstImage($r->images), $r->price, $r->currency, $r->city, '/item/'.$r->id, $r->saved_at))
            ->all();
    }

    /** Older classified ads saved from the ad detail page (/favorite-ads). */
    private function legacyListings(int $customerId): array
    {
        if (! Schema::hasTable('listing_favorite') || ! Schema::hasTable('listing')) {
            return [];
        }

        return DB::table('listing_favorite as f')
            ->join('listing as l', 'l.listing_id', '=', 'f.listing_id')
            ->where('f.customer_id', $customerId)
            ->orderByDesc('f.favorite_id')
            ->limit(self::PER_SOURCE)
            ->get(['f.favorite_id', 'l.listing_id', 'l.title', 'l.price', 'f.created_at as saved_at'])
            ->map(fn ($r) => $this->row('listing', $r->listing_id, 'adverts', 'Classified', $r->title, null, $r->price, null, null, '/favourite-ads/'.$r->favorite_id, $r->saved_at))
            ->all();
    }

    private function properties(int $customerId): array
    {
        if (! Schema::hasTable('property_favourites')) {
            return [];
        }

        return DB::table('property_favourites as s')
            ->join('properties as p', 'p.id', '=', 's.property_id')
            ->where('s.user_id', $customerId)
            ->whereNull('p.deleted_at')
            ->orderByDesc('s.created_at')
            ->limit(self::PER_SOURCE)
            ->get(['p.id', 'p.slug', 'p.title', 'p.cover_image', 'p.price', 'p.currency', 'p.city', 's.created_at as saved_at'])
            ->map(fn ($r) => $this->row('property', $r->id, 'property', 'Property', $r->title, $r->cover_image, $r->price, $r->currency, $r->city, '/property/'.($r->slug ?: $r->id), $r->saved_at))
            ->all();
    }

    private function jobs(int $customerId): array
    {
        if (! Schema::hasTable('job_saves')) {
            return [];
        }

        return DB::table('job_saves as s')
            ->join('jobs as j', 'j.id', '=', 's.job_id')
            ->where('s.user_id', $customerId)
            ->orderByDesc('s.created_at')
            ->limit(self::PER_SOURCE)
            ->get(['j.id', 'j.slug', 'j.title', 'j.company_logo', 'j.logo_url', 'j.salary_max', 'j.salary_min', 'j.salary_currency', 'j.currency', 'j.city', 's.created_at as saved_at'])
            ->map(fn ($r) => $this->row(
                'job', $r->id, 'jobs', 'Job', $r->title, $r->company_logo ?: $r->logo_url,
                $r->salary_max ?: $r->salary_min, $r->salary_currency ?: $r->currency, $r->city,
                '/jobs/'.($r->slug ?: $r->id), $r->saved_at
            ))
            ->all();
    }

    private function events(int $customerId): array
    {
        if (! Schema::hasTable('events_venues_saves')) {
            return [];
        }

        return DB::table('events_venues_saves as s')
            ->join('events_venues_adverts as e', 'e.id', '=', 's.advert_id')
            ->where('s.user_id', $customerId)
            ->orderByDesc('s.created_at')
            ->limit(self::PER_SOURCE)
            ->get(['e.id', 'e.slug', 'e.title', 'e.main_image', 'e.images', 'e.ticket_price', 'e.ticket_currency', 'e.city', 's.created_at as saved_at'])
            ->map(fn ($r) => $this->row(
                'event', $r->id, 'events', 'Event / venue', $r->title, $r->main_image ?: $this->firstImage($r->images),
                $r->ticket_price, $r->ticket_currency, $r->city, '/events-venues/'.($r->slug ?: $r->id), $r->saved_at
            ))
            ->all();
    }

    /** Pages and groups the user liked. */
    private function communities(int $usersUserId): array
    {
        if (! Schema::hasTable('community_likes')) {
            return [];
        }
        $hasKind = Schema::hasColumn('communities', 'kind');

        return DB::table('community_likes as l')
            ->join('communities as c', 'c.community_id', '=', 'l.community_id')
            ->where('l.user_id', $usersUserId)
            ->whereNull('c.deleted_at')
            ->orderByDesc('l.created_at')
            ->limit(self::PER_SOURCE)
            ->get(array_merge(['c.community_id', 'c.slug', 'c.name', 'c.cover_image', 'c.city', 'l.created_at as saved_at'], $hasKind ? ['c.kind'] : []))
            ->map(fn ($r) => $this->row(
                'community', $r->community_id, 'pages', ($r->kind ?? null) === 'page' ? 'Page' : 'Group', $r->name, $r->cover_image,
                null, null, $r->city, '/community/'.($r->slug ?: $r->community_id), $r->saved_at
            ))
            ->all();
    }

    /** Social Hub posts the user saved. */
    private function posts(int $usersUserId): array
    {
        if (! Schema::hasTable('saved_posts')) {
            return [];
        }

        $rows = DB::table('saved_posts as s')
            ->join('community_posts as p', 'p.post_id', '=', 's.post_id')
            ->where('s.user_id', $usersUserId)
            ->whereNull('p.deleted_at')
            ->orderByDesc('s.created_at')
            ->limit(self::PER_SOURCE)
            ->get(['p.post_id', 'p.title', 'p.content', 'p.cover_image', 'p.media', 'p.city', 's.created_at as saved_at']);

        $communityByPost = $rows->isEmpty() ? collect() : DB::table('community_post_communities as pc')
            ->join('communities as c', 'c.community_id', '=', 'pc.community_id')
            ->whereIn('pc.post_id', $rows->pluck('post_id'))
            ->orderByDesc('pc.is_primary')
            ->get(['pc.post_id', 'c.slug', 'c.community_id', 'c.name'])
            ->unique('post_id')
            ->keyBy('post_id');

        return $rows->map(function ($r) use ($communityByPost) {
            $community = $communityByPost->get($r->post_id);
            $href = $community
                ? '/community/'.($community->slug ?: $community->community_id).'?post='.$r->post_id
                : '/communities';
            $title = $r->title ?: Str::limit(trim(strip_tags((string) $r->content)), 90) ?: 'Saved post';
            $item = $this->row('post', $r->post_id, 'posts', 'Post', $title, $r->cover_image ?: $this->firstImage($r->media), null, null, $r->city, $href, $r->saved_at);
            $item['subtitle'] = $community->name ?? null;

            return $item;
        })->all();
    }

    private function row(string $type, $id, string $group, string $typeLabel, ?string $title, ?string $image, $price, ?string $currency, ?string $city, string $href, $savedAt): array
    {
        return [
            'key' => $type.':'.$id,
            'type' => $type,
            'id' => (string) $id,
            'group' => $group,
            'type_label' => $typeLabel,
            'title' => $title ?: 'Untitled',
            'image' => $image ?: null,
            'price' => $price !== null && $price !== '' ? (float) $price : null,
            'currency' => $currency ?: null,
            'city' => $city ?: null,
            'subtitle' => null,
            'href' => $href,
            'saved_at' => $savedAt ? (string) $savedAt : null,
        ];
    }

    /** First image from a JSON list of paths or {path|url|image_path} objects. */
    private function firstImage($images): ?string
    {
        if (! $images) {
            return null;
        }
        $list = is_string($images) ? json_decode($images, true) : $images;
        if (! is_array($list) || ! $list) {
            return is_string($images) && ! str_starts_with(trim($images), '[') ? $images : null;
        }
        $first = reset($list);
        if (is_array($first)) {
            return $first['url'] ?? $first['path'] ?? $first['image_path'] ?? $first['image'] ?? null;
        }

        return is_string($first) ? $first : null;
    }
}
