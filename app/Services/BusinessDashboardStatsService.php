<?php

namespace App\Services;

use App\Helpers\MediaUrlHelper;
use App\Models\AffiliateApplication;
use App\Models\BusinessAffiliateOffer;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BusinessDashboardStatsService
{
    /** Category aliases share the inventory's table, owner and lifecycle definitions. */
    private const CATEGORY_TYPES = [
        'vehicles' => ['vehicles'], 'property' => ['properties'], 'jobs' => ['jobs'],
        'buy-sell' => ['buy-sell'], 'services' => ['services'], 'books' => ['books'],
        'software' => ['templates'], 'events' => ['events-venues'], 'funding' => ['funding'],
        'donations' => ['donations'], 'classifieds' => ['ads'], 'resorts' => ['resorts-travel'],
        'images' => ['images'], 'investment' => ['sponsored'],
        'adverts' => ['sponsored', 'featured', 'promoted', 'banners'],
    ];

    /** @var array<string, array{tables: string[], title: string[], image: string[]}> */
    private const CATEGORY_TABLES = [
        'stores' => ['tables' => ['store_products'], 'title' => ['title', 'name', 'product_name'], 'image' => ['image_url', 'image', 'main_image', 'thumbnail']],
    ];

    public function build(string $category, ?int $customerId, ?int $userId): array
    {
        $category = strtolower(trim($category ?: 'business'));
        $stats = $this->emptyStats();
        $business = $customerId ? CustomerBusiness::where('customer_id', $customerId)->first() : null;

        // Affiliate offers created through the API are owned by customer_id (JWT), not users.user_id
        $this->applyAffiliateStats($stats, $customerId ?: $userId);
        $this->applyBusinessProfileStats($stats, $business);
        $customer = $customerId ? Customer::find($customerId) : null;
        $inventory = app(UserAdvertInventoryService::class);
        // Never use the caller-supplied users ID as a substitute for a customer.
        $rows = $customer && isset(self::CATEGORY_TYPES[$category])
            ? $inventory->forCustomer($customer)->all()->whereIn('type', self::CATEGORY_TYPES[$category])->values()
            : collect();
        if ($category === 'investment') {
            $rows = $rows->where('advert_type', 'business')->values();
        }
        $summary = $inventory->summary($rows);
        $stats['listings'] = $summary['total'];
        $stats['active_listings'] = $summary['active'];
        if (in_array($category, ['images', 'investment'], true)) {
            $stats['views'] = $summary['views'];
            $stats['saves'] = $summary['saves'];
            $stats['downloads'] = (int) $rows->sum(fn ($row) => $row['stats']['downloads'] ?? 0);
        }
        $trends = $this->buildTrends($rows);
        $recentListings = $rows->sortByDesc('created_at')->take(8)->map(fn ($row) => [
            'id' => $row['id'],
            'title' => $row['title'],
            'image_url' => $row['image'],
            'status' => $row['state'],
            'created_at' => $row['created_at'],
            'views' => (int) ($row['stats']['views'] ?? 0),
        ])->values()->all();

        if (! isset(self::CATEGORY_TYPES[$category])) {
            $this->applyCategoryListingCount($stats, $category, $customerId, $userId);
            $table = $this->resolveListingTable($category);
            if ($table && Schema::hasColumn($table, 'is_active')) {
                $stats['active_listings'] = (int) $this->ownerQuery($table, $customerId, $userId)?->where('is_active', true)->count();
            }
            $trends = $table ? $this->buildLegacyTrends($table, $customerId, $userId) : $trends;
            $recentListings = $table ? $this->fetchRecentListings($table, $category, $customerId, $userId) : [];
        }

        if ($category === 'affiliate') {
            $stats['listings'] = $stats['offers'];
        }
        if ($category === 'stores') {
            $stats['products'] = $stats['listings'];
        }
        if (in_array($category, ['adverts', 'funding', 'donations'], true)) {
            $stats['campaigns'] = $stats['listings'];
        }

        $propertyInsights = null;
        if ($category === 'property') {
            $propertyInsights = $this->propertyInsights($customerId);
            if ($propertyInsights) {
                $stats['listings'] = $propertyInsights['total'];
                $stats['views'] = $propertyInsights['views'];
                $stats['enquiries'] = $propertyInsights['enquiries'];
                $recentListings = $propertyInsights['recent'] ?: $recentListings;
            }
        }

        $overview = null;
        if ($category !== 'property' && CategoryOverviewService::supports($category)) {
            $overview = app(CategoryOverviewService::class)->build(
                $category,
                $customer,
                $stats
            );
        }

        return [
            'category' => $category,
            'overview' => $overview,
            'property' => $propertyInsights,
            'stats' => $stats,
            'trends' => $trends,
            'performance' => $this->buildPerformance($stats, $business, $recentListings),
            'recent_listings' => $recentListings,
            'affiliate_summary' => [
                'offers' => (int) ($stats['offers'] ?? 0),
                'pending_applicants' => (int) ($stats['applicants'] ?? 0),
                'total_applications' => (int) ($stats['applications'] ?? 0),
                'sales_count' => (int) ($stats['sales'] ?? 0),
                'sales_volume' => (float) ($stats['affiliate_sales_volume'] ?? 0),
                'commissions_owed_to_promoters' => (float) ($stats['affiliate_commissions_owed'] ?? 0),
                'who_pays' => 'business',
                'who_is_paid' => 'promoter',
            ],
            'updated_at' => now()->toIso8601String(),
        ];
    }

    private function emptyStats(): array
    {
        return [
            'listings' => 0,
            'orders' => 0,
            'views' => 0,
            'leads' => 0,
            'enquiries' => 0,
            'applications' => 0,
            'affiliates' => 0,
            'offers' => 0,
            'applicants' => 0,
            'hops' => 0,
            'products' => 0,
            'campaigns' => 0,
            'tickets' => 0,
            'sales' => 0,
            'rating' => null,
            'pledges' => 0,
            'goal' => 0,
            'visits' => 0,
            'donors' => 0,
            'raised' => 0,
            'replies' => 0,
            'bookings' => 0,
            'interest' => 0,
            'impressions' => 0,
            'clicks' => 0,
        ];
    }

    private function applyAffiliateStats(array &$stats, ?int $userId): void
    {
        if (! $userId || ! Schema::hasTable('business_affiliate_offers')) {
            return;
        }

        $offerQuery = BusinessAffiliateOffer::where('user_id', $userId);
        $stats['offers'] = (clone $offerQuery)->count();
        $stats['affiliates'] = $stats['offers'];
        $stats['views'] = (int) (clone $offerQuery)->sum('views');
        $stats['clicks'] = (int) (clone $offerQuery)->sum('clicks');
        $stats['hops'] = $stats['clicks'];

        $offerIds = (clone $offerQuery)->pluck('id');
        if (Schema::hasTable('affiliate_applications') && $offerIds->isNotEmpty()) {
            $stats['applicants'] = AffiliateApplication::whereIn('business_affiliate_offer_id', $offerIds)
                ->where('status', 'pending')
                ->count();
            $stats['applications'] = AffiliateApplication::whereIn('business_affiliate_offer_id', $offerIds)->count();
            $stats['orders'] = AffiliateApplication::whereIn('business_affiliate_offer_id', $offerIds)
                ->where('status', 'approved')
                ->count();
        }

        if (Schema::hasTable('affiliate_hop_conversions') && $offerIds->isNotEmpty()) {
            $conv = DB::table('affiliate_hop_conversions')
                ->whereIn('business_affiliate_offer_id', $offerIds);
            $stats['sales'] = (clone $conv)->count();
            $stats['affiliate_sales_volume'] = round((float) (clone $conv)->sum('sale_amount'), 2);
            $stats['affiliate_commissions_owed'] = round((float) (clone $conv)->sum('commission_amount'), 2);
        }
    }

    private function applyBusinessProfileStats(array &$stats, ?CustomerBusiness $business): void
    {
        if (! $business) {
            return;
        }

        $profile = is_array($business->category_profile) ? $business->category_profile : [];
        $stats['leads'] = max($stats['leads'], (int) ($profile['leads'] ?? 0));
        $stats['enquiries'] = max($stats['enquiries'], (int) ($profile['enquiries'] ?? $stats['leads']));
        if ($stats['views'] === 0) {
            $stats['views'] = (int) ($profile['views_30d'] ?? $business->views ?? 0);
        }
    }

    private function applyCategoryListingCount(array &$stats, string $category, ?int $customerId, ?int $userId): void
    {
        $table = $this->resolveListingTable($category);
        if (! $table) {
            return;
        }

        $count = $this->countForOwner($table, $customerId, $userId);
        if ($count > 0) {
            $stats['listings'] = $count;
        }
    }

    private function resolveListingTable(string $category): ?string
    {
        $config = self::CATEGORY_TABLES[$category] ?? null;
        if (! $config) {
            return null;
        }

        foreach ($config['tables'] as $table) {
            if (Schema::hasTable($table)) {
                return $table;
            }
        }

        return null;
    }

    private function countForOwner(string $table, ?int $customerId, ?int $userId): int
    {
        return (int) $this->ownerQuery($table, $customerId, $userId)?->count();
    }

    private function ownerQuery(string $table, ?int $customerId, ?int $userId)
    {
        $q = DB::table($table);
        if ($table === 'store_products') {
            return $customerId && Schema::hasTable('customer_store')
                ? $q->whereIn('store_id', DB::table('customer_store')->where('customer_id', $customerId)->select('store_id'))
                : $q->whereRaw('1 = 0');
        }
        if ($customerId && Schema::hasColumn($table, 'customer_id')) {
            return $q->where('customer_id', $customerId);
        }
        if ($userId && Schema::hasColumn($table, 'user_id')) {
            return $q->where('user_id', $userId);
        }

        return null;
    }

    private function emptyTrends(): array
    {
        return collect(range(6, 0))->map(function (int $daysAgo) {
            $date = Carbon::today()->subDays($daysAgo);

            return [
                'date' => $date->toDateString(),
                'label' => $date->format('M j'),
                'listings' => 0,
                'views' => 0,
                'leads' => 0,
            ];
        })->values()->all();
    }

    private function buildLegacyTrends(string $table, ?int $customerId, ?int $userId): array
    {
        if (! Schema::hasColumn($table, 'created_at')) {
            return $this->emptyTrends();
        }

        $base = $this->ownerQuery($table, $customerId, $userId);
        if (! $base) {
            return $this->emptyTrends();
        }

        $from = Carbon::today()->subDays(6)->startOfDay();
        $rows = (clone $base)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        return collect(range(6, 0))->map(function (int $daysAgo) use ($rows) {
            $date = Carbon::today()->subDays($daysAgo);
            $key = $date->toDateString();

            return [
                'date' => $key,
                'label' => $date->format('M j'),
                'listings' => (int) ($rows[$key] ?? 0),
                'views' => 0,
                'leads' => 0,
            ];
        })->values()->all();
    }

    private function fetchRecentListings(string $table, string $category, ?int $customerId, ?int $userId, int $limit = 8): array
    {
        $base = $this->ownerQuery($table, $customerId, $userId);
        if (! $base) {
            return [];
        }

        $config = self::CATEGORY_TABLES[$category] ?? ['title' => ['title', 'name'], 'image' => ['image', 'main_image']];
        $query = clone $base;
        if (Schema::hasColumn($table, 'created_at')) {
            $query->orderByDesc('created_at');
        } elseif (Schema::hasColumn($table, 'id')) {
            $query->orderByDesc('id');
        }

        $rows = $query->limit($limit)->get();
        $items = [];

        foreach ($rows as $row) {
            $arr = (array) $row;
            $title = $this->pickField($arr, $config['title']) ?: 'Listing #'.($arr['id'] ?? '');
            $image = $this->resolveRowImage($arr, $config['image']);
            $status = $this->pickField($arr, ['status', 'listing_status', 'approval_status']) ?: (isset($arr['is_active']) && ! $arr['is_active'] ? 'paused' : 'active');

            $items[] = [
                'id' => $arr['id'] ?? null,
                'title' => $title,
                'image_url' => $image,
                'status' => $status,
                'created_at' => $arr['created_at'] ?? null,
                'views' => (int) ($arr['views'] ?? $arr['views_count'] ?? 0),
            ];
        }

        return $items;
    }

    private function pickField(array $row, array $candidates): ?string
    {
        foreach ($candidates as $key) {
            if (! empty($row[$key]) && is_scalar($row[$key])) {
                return (string) $row[$key];
            }
        }

        return null;
    }

    private function resolveRowImage(array $row, array $candidates): ?string
    {
        $direct = $this->pickField($row, $candidates);
        if ($direct) {
            return MediaUrlHelper::resolve($direct);
        }

        foreach (['attachments', 'images', 'gallery', 'media'] as $jsonCol) {
            if (empty($row[$jsonCol])) {
                continue;
            }
            $decoded = is_string($row[$jsonCol]) ? json_decode($row[$jsonCol], true) : $row[$jsonCol];
            if (! is_array($decoded)) {
                continue;
            }
            $first = $decoded[0] ?? null;
            if (is_string($first)) {
                return MediaUrlHelper::resolve($first);
            }
            if (is_array($first)) {
                $path = $first['url'] ?? $first['path'] ?? $first['file_path'] ?? $first['image_path'] ?? null;
                if ($path) {
                    return MediaUrlHelper::resolve($path);
                }
            }
        }

        return null;
    }

    private function buildTrends(Collection $rows): array
    {
        $counts = $rows->filter(fn ($row) => ! empty($row['created_at']))
            ->groupBy(fn ($row) => Carbon::parse($row['created_at'])->toDateString())
            ->map->count();

        return collect(range(6, 0))->map(function (int $daysAgo) use ($counts) {
            $date = Carbon::today()->subDays($daysAgo);

            return [
                'date' => $date->toDateString(),
                'label' => $date->format('M j'),
                'listings' => (int) ($counts[$date->toDateString()] ?? 0),
                'views' => 0,
                'leads' => 0,
            ];
        })->values()->all();
    }

    private function buildPerformance(array $stats, ?CustomerBusiness $business, array $recentListings): array
    {
        $listings = max(1, (int) ($stats['active_listings'] ?? 0));
        $views = (int) ($stats['views'] ?? 0);
        $clicks = (int) ($stats['clicks'] ?? 0);
        $leads = (int) ($stats['leads'] ?? 0);
        $applications = (int) ($stats['applications'] ?? 0);
        $approved = (int) ($stats['orders'] ?? 0);
        $offers = max(1, (int) ($stats['offers'] ?? 0));

        $profileScore = 0;
        if ($business) {
            if (! empty($business->business_name)) {
                $profileScore += 25;
            }
            if (! empty($business->business_logo)) {
                $profileScore += 25;
            }
            if (! empty($business->business_description) || ! empty($business->description)) {
                $profileScore += 25;
            }
            if (! empty($business->business_email) || ! empty($business->phone)) {
                $profileScore += 25;
            }
        }

        $ctr = $views > 0 ? min(100, round(($clicks / $views) * 100, 1)) : 0;
        $leadRate = $views > 0 ? min(100, round(($leads / $views) * 100, 1)) : 0;
        $affiliateRate = $applications > 0 ? min(100, round(($approved / $applications) * 100, 1)) : 0;
        $activityRate = min(100, count($recentListings) * 12);

        return [
            [
                'key' => 'profile',
                'label' => 'Profile completeness',
                'value' => $profileScore,
                'max' => 100,
                'percent' => $profileScore,
            ],
            [
                'key' => 'listings',
                'label' => 'Active listings',
                'value' => (int) ($stats['active_listings'] ?? 0),
                'max' => max($listings, 10),
                'percent' => min(100, round(((int) ($stats['active_listings'] ?? 0) / max($listings, 10)) * 100)),
            ],
            [
                'key' => 'engagement',
                'label' => 'Click-through rate',
                'value' => $ctr,
                'max' => 100,
                'percent' => $ctr,
            ],
            [
                'key' => 'affiliates',
                'label' => 'Affiliate approval rate',
                'value' => $affiliateRate,
                'max' => 100,
                'percent' => $affiliateRate,
            ],
            [
                'key' => 'leads',
                'label' => 'Lead conversion',
                'value' => $leadRate,
                'max' => 100,
                'percent' => $leadRate,
            ],
            [
                'key' => 'offers',
                'label' => 'Affiliate offers live',
                'value' => (int) ($stats['offers'] ?? 0),
                'max' => max($offers, 5),
                'percent' => min(100, round(((int) ($stats['offers'] ?? 0) / max($offers, 5)) * 100)),
            ],
        ];
    }

    /**
     * Numbers a property business cares about, from the properties it owns
     * (properties.user_id holds the customer id).
     */
    private function propertyInsights(?int $customerId): ?array
    {
        if (! $customerId || ! Schema::hasTable('properties') || ! Schema::hasColumn('properties', 'user_id')) {
            return null;
        }

        $has = fn (string $c) => Schema::hasColumn('properties', $c);
        $base = fn () => DB::table('properties')->where('user_id', $customerId)
            ->when($has('deleted_at'), fn ($q) => $q->whereNull('deleted_at'));

        $rows = $base()->get();
        $isSale = fn ($r) => in_array(strtolower((string) ($r->category ?? '')), ['buy', 'sale', 'auction', 'invest'], true);
        $isRent = fn ($r) => in_array(strtolower((string) ($r->category ?? '')), ['rent', 'lease'], true);
        $status = fn ($r) => strtolower((string) ($r->sale_status ?? 'available'));
        $live = fn ($r) => $status($r) === 'available' && (bool) ($r->active ?? true);

        $availableSale = $rows->filter(fn ($r) => $isSale($r) && $live($r));
        $availableRent = $rows->filter(fn ($r) => $isRent($r) && $live($r));

        $recent = $rows->sortByDesc('id')->take(6)->map(fn ($r) => [
            'id' => $r->id,
            'title' => $r->title,
            'city' => $r->city ?? null,
            'category' => $r->category ?? null,
            'sale_status' => $status($r),
            'price' => isset($r->price) ? (float) $r->price : null,
            'currency' => $r->currency ?? null,
            'views' => (int) ($r->views ?? 0),
            'enquiries' => (int) ($r->enquiries ?? 0),
            'image' => $r->cover_image ?? null,
        ])->values()->all();

        return [
            'total' => $rows->count(),
            'for_sale' => $availableSale->count(),
            'to_rent' => $availableRent->count(),
            'under_offer' => $rows->filter(fn ($r) => $status($r) === 'under_offer')->count(),
            'sold' => $rows->filter(fn ($r) => $status($r) === 'sold')->count(),
            'let' => $rows->filter(fn ($r) => $status($r) === 'let')->count(),
            'pending_approval' => $has('approved') ? $rows->filter(fn ($r) => ! ($r->approved ?? true))->count() : 0,
            'featured' => $rows->filter(fn ($r) => ! empty($r->featured_until) && strtotime((string) $r->featured_until) > time())->count(),
            'views' => (int) $rows->sum('views'),
            'saves' => (int) $rows->sum('saves'),
            'enquiries' => (int) $rows->sum('enquiries'),
            'portfolio_value' => round((float) $availableSale->sum('price'), 2),
            'sold_value' => round((float) $rows->filter(fn ($r) => $status($r) === 'sold')->sum(fn ($r) => (float) ($r->sold_price ?: $r->price)), 2),
            'monthly_rent_roll' => round((float) $availableRent->sum('price'), 2),
            'currency' => $rows->pluck('currency')->filter()->first(),
            'recent' => $recent,
        ];
    }
}
