<?php

namespace App\Services;

use App\Helpers\CommunityAuthHelper;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Every advert a customer owns, across verticals, with performance and expiry.
 *
 * Each source lists candidate column names; the first that exists in the table is used,
 * so the inventory keeps working while vertical schemas drift.
 */
class UserAdvertInventoryService
{
    public const EXPIRING_DAYS = 7;

    /**
     * owner: 'customer' = customer.customer_id, 'users' = linked users.user_id.
     * pause: ['column' => bool column] or ['column' => status column, 'paused' => value, 'active' => value].
     */
    private const SOURCES = [
        'ads' => [
            'label' => 'Classified ad', 'table' => 'listing', 'pk' => 'listing_id',
            'owner' => 'customer', 'owner_column' => 'customer_id',
            'title' => ['title', 'display_name'], 'image' => [],
            'expires' => ['end_date', 'paid_expires_at'],
            'promotions' => ['featured_expires_at' => 'Featured', 'promoted_expires_at' => 'Promoted', 'sponsored_expires_at' => 'Sponsored'],
            'stats' => [],
            'view' => '/ads-detail/{slug}', 'tab' => 'ads',
        ],
        'jobs' => [
            'label' => 'Job', 'table' => 'jobs', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => [],
            'active_flag' => ['is_active'],
            'expires' => ['expires_at'],
            'promotions' => ['featured_until' => 'Featured', 'sponsored_until' => 'Sponsored', 'promoted_until' => 'Promoted', 'promotion_expires_at' => 'Promoted'],
            'stats' => ['views' => ['views_count', 'views'], 'applications' => ['applications_count'], 'saves' => ['saves_count']],
            'view' => '/jobs/{id}', 'tab' => 'jobs',
            'pause' => ['column' => 'is_active'],
        ],
        'job-seekers' => [
            'label' => 'Job search profile', 'table' => 'job_seekers', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title', 'headline', 'full_name', 'name'], 'image' => [],
            'active_flag' => ['is_active'],
            'expires' => [],
            'promotions' => ['featured_until' => 'Featured', 'sponsored_until' => 'Sponsored', 'promoted_until' => 'Promoted'],
            'stats' => ['views' => ['views_count', 'views']],
            'view' => null, 'tab' => 'jobseeker',
            'pause' => ['column' => 'is_active'],
        ],
        'properties' => [
            'label' => 'Property', 'table' => 'properties', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['cover_image'],
            'active_flag' => ['active'],
            'expires' => [],
            'promotions' => ['featured_until' => 'Featured', 'sponsored_until' => 'Sponsored', 'promoted_until' => 'Promoted'],
            'stats' => ['views' => ['views'], 'saves' => ['saves'], 'enquiries' => ['enquiries']],
            'view' => '/property/{id}', 'tab' => 'properties',
            'pause' => ['column' => 'active'],
        ],
        'vehicles' => [
            'label' => 'Vehicle', 'table' => 'vehicles', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['main_image'],
            'active_flag' => ['is_active'], 'payment' => ['payment_status'],
            'expires' => ['expires_at'],
            'promotions' => [],
            'stats' => ['views' => ['views'], 'saves' => ['saves'], 'enquiries' => ['enquiries'], 'clicks' => ['clicks']],
            'view' => '/vehicles/{id}', 'tab' => 'vehicles',
            'pause' => ['column' => 'is_active'],
        ],
        'books' => [
            'label' => 'Book', 'table' => 'books', 'pk' => 'id',
            'owner' => 'users', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['cover_image'],
            'expires' => ['expires_at'],
            'promotions' => [],
            'stats' => ['views' => ['views_count'], 'saves' => ['saves_count']],
            'view' => '/books/{slug}', 'tab' => 'books',
        ],
        'services' => [
            'label' => 'Service', 'table' => 'services', 'pk' => 'id',
            'owner' => 'users', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => [],
            'expires' => [],
            'promotions' => ['promotion_expires_at' => 'Promoted'],
            'stats' => ['views' => ['views'], 'enquiries' => ['enquiries']],
            'view' => '/services/{id}', 'tab' => 'services',
            'pause' => ['column' => 'status', 'paused' => 'paused', 'active' => 'active'],
        ],
        'buy-sell' => [
            'label' => 'Buy & Sell', 'table' => 'buysell_adverts', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['images'],
            'expires' => ['expires_at'],
            'promotions' => ['promotion_end_date' => 'Promoted'],
            'stats' => ['views' => ['views_count'], 'saves' => ['saves_count']],
            'view' => '/item/{id}', 'tab' => 'buy-sell',
            'pause' => ['column' => 'status', 'paused' => 'paused', 'active' => 'active'],
        ],
        'events-venues' => [
            'label' => 'Event / venue', 'table' => 'events_venues_adverts', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title', 'venue_name'], 'image' => ['main_image', 'images'],
            'active_flag' => ['is_active'],
            'expires' => ['expires_at', 'event_end_date'],
            'promotions' => ['promotion_expires' => 'Promoted'],
            'stats' => ['views' => ['views_count'], 'saves' => ['saves_count'], 'enquiries' => ['enquiries_count']],
            'view' => '/events-venues/{slug}', 'tab' => 'events-venues',
            'pause' => ['column' => 'is_active'],
        ],
        'resorts-travel' => [
            'label' => 'Resort / travel', 'table' => 'resorts_travel_adverts', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title', 'business_name'], 'image' => ['main_image', 'images'],
            'active_flag' => ['is_active'],
            'expires' => ['availability_end'],
            'promotions' => [],
            'stats' => [],
            'view' => '/resorts-travel/{slug}', 'tab' => 'resorts-travel',
            'pause' => ['column' => 'is_active'],
        ],
        'sponsored' => [
            'label' => 'Sponsored advert', 'table' => 'sponsored_adverts', 'pk' => 'sponsored_advert_id',
            'owner' => 'customer', 'owner_column' => 'created_by',
            'title' => ['title'], 'image' => ['main_image'],
            'active_flag' => ['is_active'], 'payment' => ['payment_status'],
            'expires' => ['sponsorship_end_date'],
            'promotions' => [],
            'stats' => ['views' => ['views_count'], 'saves' => ['saves_count']],
            'view' => '/sponsored-adverts/{slug}', 'tab' => 'sponsored',
        ],
        'featured' => [
            'label' => 'Featured advert', 'table' => 'featured_adverts', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'customer_id',
            'title' => ['title'], 'image' => ['images'],
            'active_flag' => ['is_active'], 'payment' => ['payment_status'],
            'expires' => ['expires_at'],
            'promotions' => [],
            'stats' => ['views' => ['view_count', 'views_count'], 'saves' => ['save_count', 'saves_count']],
            'view' => '/featured-adverts/{id}', 'tab' => 'featured',
        ],
        'promoted' => [
            'label' => 'Promoted advert', 'table' => 'promoted_adverts', 'pk' => 'id',
            'owner' => 'users', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['main_image'],
            'active_flag' => ['is_active'],
            'expires' => ['promotion_end'],
            'promotions' => [],
            'stats' => ['views' => ['views_count'], 'saves' => ['saves_count'], 'clicks' => ['clicks_count']],
            'view' => '/promoted-adverts/{slug}', 'tab' => 'promoted',
        ],
        'banners' => [
            'label' => 'Banner ad', 'table' => 'banner_ads', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title', 'business_name'], 'image' => ['banner_image'],
            'active_flag' => ['is_active'],
            'expires' => ['validity_end', 'promotion_end'],
            'promotions' => [],
            'stats' => ['views' => ['views_count'], 'clicks' => ['clicks_count']],
            'view' => null, 'tab' => 'banners',
            'pause' => ['column' => 'is_active'],
        ],
        'funding' => [
            'label' => 'Funding project', 'table' => 'funding_projects', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'customer_id',
            'title' => ['title'], 'image' => ['cover_image'],
            'active_flag' => ['is_active'],
            'expires' => ['funding_ends_at', 'end_date'],
            'promotions' => [],
            'stats' => ['views' => ['views_count']],
            'view' => '/funding/project/{id}', 'tab' => 'funding',
        ],
        'donations' => [
            'label' => 'Donation campaign', 'table' => 'donations', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['cover_image', 'images'],
            'active_flag' => ['is_active'],
            'expires' => ['end_date', 'deadline'],
            'promotions' => [],
            'stats' => ['views' => ['views_count']],
            'view' => '/donations/{id}', 'tab' => 'donations',
        ],
        'images' => [
            'label' => 'Image / video', 'table' => 'images_adverts', 'pk' => 'id',
            'owner' => 'users', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['main_image', 'thumbnail'],
            'active_flag' => ['is_active'],
            'expires' => [], 'promotions' => [],
            'stats' => ['views' => ['views_count'], 'saves' => ['saves_count'], 'downloads' => ['downloads_count']],
            'view' => '/images/{slug}', 'tab' => 'images',
            'manage_path' => '/dashboard?tab=images',
        ],
        'templates' => [
            'label' => 'Template', 'table' => 'business_templates', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'user_id',
            'title' => ['title'], 'image' => ['preview_image'],
            'expires' => [],
            'promotions' => ['premium_until' => 'Premium'],
            'stats' => ['views' => ['views']],
            'view' => null, 'tab' => 'templates',
        ],
        'visas' => [
            'label' => 'Visa / scholarship', 'table' => 'visa_scholarships', 'pk' => 'id',
            'owner' => 'customer', 'owner_column' => 'customer_id',
            'title' => ['title'], 'image' => ['image'],
            'expires' => ['deadline'],
            'promotions' => [],
            'stats' => ['views' => ['views_count']],
            'view' => '/visas-scholarships/{id}', 'tab' => 'visas',
        ],
    ];

    /** Status values that mean the owner switched the advert off. */
    private const PAUSED_STATUSES = ['paused', 'inactive', 'disabled', 'draft'];

    private const PENDING_STATUSES = ['pending', 'pending_payment', 'pending_review', 'awaiting_payment', 'unpaid', 'under_review', 'submitted'];

    private const REJECTED_STATUSES = ['rejected', 'suspended', 'declined', 'blocked'];

    private int $customerId;

    private ?int $usersUserId;

    /** @var array<string, string[]> */
    private array $columnCache = [];

    /** Advert types that are goods for sale, so they can be marked sold (dashboard Sales). */
    public const SELLABLE_TYPES = ['ads', 'buy-sell', 'properties', 'vehicles', 'books', 'featured', 'promoted', 'sponsored'];

    /** @var array<string, bool>|null advert keys ("type:id") the owner marked as sold */
    private ?array $soldKeys = null;

    /** @var array<string, int>|null share counts by advert key ("type:id") */
    private ?array $shareCounts = null;

    public function forCustomer(Customer $customer): self
    {
        $clone = clone $this;
        $clone->customerId = (int) $customer->customer_id;
        $clone->usersUserId = CommunityAuthHelper::usersUserId($customer, false);
        $clone->soldKeys = null;
        $clone->shareCounts = null;
        $clone->verifiedSpend = null;

        return $clone;
    }

    public static function types(): array
    {
        return collect(self::SOURCES)->map(fn ($s, $key) => ['key' => $key, 'label' => $s['label'], 'tab' => $s['tab']])->values()->all();
    }

    public function all(): Collection
    {
        $rows = collect();
        foreach (self::SOURCES as $type => $source) {
            $rows = $rows->merge($this->fromSource($type, $source));
        }

        return $rows;
    }

    /** Category figures must include every owned row, not just the inventory preview limit. */
    public function dashboardRows(array $types): Collection
    {
        $rows = collect();
        foreach (array_unique($types) as $type) {
            if (isset(self::SOURCES[$type])) {
                $rows = $rows->merge($this->fromSource($type, self::SOURCES[$type], null));
            }
        }

        return $rows;
    }

    public function summary(Collection $rows): array
    {
        $sumStat = fn (string $key) => (int) $rows->sum(fn ($r) => $r['stats'][$key] ?? 0);

        return [
            'total' => $rows->count(),
            'active' => $rows->where('state', 'active')->count(),
            'expiring_soon' => $rows->where('expiring_soon', true)->count(),
            'expired' => $rows->where('state', 'expired')->count(),
            'paused' => $rows->where('state', 'paused')->count(),
            'sold' => $rows->where('state', 'sold')->count(),
            'pending' => $rows->where('state', 'pending')->count(),
            'views' => $sumStat('views'),
            'saves' => $sumStat('saves'),
            'enquiries' => $sumStat('enquiries') + $sumStat('applications'),
            'clicks' => $sumStat('clicks'),
            'shares' => $sumStat('shares'),
        ];
    }

    /**
     * Pause or re-activate one of the customer's own adverts.
     *
     * @return array{ok: bool, message: string}
     */
    public function setPaused(string $type, string $id, bool $pause): array
    {
        $source = self::SOURCES[$type] ?? null;
        if (! $source || empty($source['pause']) || ! Schema::hasTable($source['table'])) {
            return ['ok' => false, 'message' => 'This advert type cannot be paused here.'];
        }

        $row = $this->ownedQuery($type, $source)?->where($source['pk'], $id)->first();
        if (! $row) {
            return ['ok' => false, 'message' => 'Advert not found.'];
        }

        $current = $this->mapRow($type, $source, (array) $row);
        if ($pause && ! in_array($current['state'], ['active'], true)) {
            return ['ok' => false, 'message' => 'Only live adverts can be paused.'];
        }
        if (! $pause && $current['state'] !== 'paused') {
            return ['ok' => false, 'message' => 'Only paused adverts can be re-activated.'];
        }

        $pauseConfig = $source['pause'];
        $value = isset($pauseConfig['paused'])
            ? ($pause ? $pauseConfig['paused'] : $pauseConfig['active'])
            : ! $pause;

        $update = [$pauseConfig['column'] => $value];
        if (in_array('updated_at', $this->columns($source['table']), true)) {
            $update['updated_at'] = now();
        }

        DB::table($source['table'])->where($source['pk'], $id)->update($update);

        return ['ok' => true, 'message' => $pause ? 'Advert paused' : 'Advert is live again'];
    }

    /**
     * Resubmit one of the customer's own expired adverts. It counts as a post against their allowance.
     *
     * @return array{ok: bool, message: string}
     */
    public function renew(Customer $customer, string $type, string $id): array
    {
        $source = self::SOURCES[$type] ?? null;
        $rule = AdvertExpiryService::rule($type);
        if (! $source || ! $rule || ! Schema::hasTable($source['table']) || ! Schema::hasColumn($source['table'], 'expired_at')) {
            return ['ok' => false, 'message' => 'This advert type cannot be renewed.'];
        }

        $row = $this->ownedQuery($type, $source)?->where($source['pk'], $id)->first();
        if (! $row) {
            return ['ok' => false, 'message' => 'Advert not found.'];
        }
        $row = (array) $row;
        if (empty($row['expired_at'])) {
            return ['ok' => false, 'message' => 'Only expired adverts can be renewed.'];
        }
        if (in_array($row[$rule['sold_column'] ?? ''] ?? null, ['sold', 'let'], true) || isset($this->soldKeys()["{$type}:{$id}"])) {
            return ['ok' => false, 'message' => 'This advert is marked as sold, so it cannot be renewed.'];
        }

        if ($blocked = PostingGuard::consumeQuota($customer)) {
            return ['ok' => false, 'message' => $blocked->getData(true)['message'] ?? 'Posting limit reached.'];
        }

        $subscribed = app(SubscriptionMembershipService::class)->activeFor((int) $customer->customer_id) !== null;
        $days = app(AdvertExpiryService::class)->daysFor($rule, $subscribed);

        $update = $rule['on'] + ['expired_at' => null, 'renewed_at' => now()];
        if (! empty($rule['extend']) && Schema::hasColumn($source['table'], $rule['extend'])) {
            $update[$rule['extend']] = $days ? now()->addDays($days) : null;
        }
        if (in_array('updated_at', $this->columns($source['table']), true)) {
            $update['updated_at'] = now();
        }
        DB::table($source['table'])->where($source['pk'], $id)->update($update);

        return ['ok' => true, 'message' => $days ? "Advert renewed for {$days} days." : 'Advert renewed until it is sold.'];
    }

    // ------------------------------------------------------------------

    private function fromSource(string $type, array $source, ?int $limit = 500): Collection
    {
        if (! Schema::hasTable($source['table'])) {
            return collect();
        }

        try {
            $query = $this->ownedQuery($type, $source);
            if (! $query) {
                return collect();
            }

            if ($limit !== null) {
                $query->limit($limit);
            }

            return $query->orderByDesc($source['pk'])->get()
                ->map(fn ($row) => $this->mapRow($type, $source, (array) $row));
        } catch (Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function editLegacyClassified(string $id, array $data): bool
    {
        $source = self::SOURCES['ads'];
        $query = $this->ownedQuery('ads', $source);
        if (!$query || !(clone $query)->where($source['pk'], $id)->exists()) return false;
        $update = ['title' => strip_tags($data['title'])];
        if (in_array('description', $this->columns($source['table']), true)) $update['description'] = strip_tags($data['description'] ?? '');
        $query->where($source['pk'], $id)->update($update);
        return true;
    }

    private function ownedQuery(string $type, array $source)
    {
        $ownerId = $source['owner'] === 'users' ? $this->usersUserId : $this->customerId;
        if (! $ownerId || ! in_array($source['owner_column'], $this->columns($source['table']), true)) {
            return null;
        }

        $query = DB::table($source['table'])->where($source['owner_column'], $ownerId);
        if (in_array('deleted_at', $this->columns($source['table']), true)) {
            $query->whereNull('deleted_at');
        }

        return $query;
    }

    private ?array $verifiedSpend = null;

    private function spendFor(string $type, string $id): array
    {
        if ($this->verifiedSpend === null) {
            $this->verifiedSpend = [];
            if (Schema::hasTable('verified_payment_references')) {
                foreach (DB::table('verified_payment_references')->where('user_id', $this->customerId)->where('status', 'completed')->get(['purchase_type', 'purchase_id', 'amount', 'currency']) as $payment) {
                    $this->verifiedSpend[(string) $payment->purchase_type.':'.(string) $payment->purchase_id][] = $payment;
                }
            }
        }
        $aliases = [
            'ads' => ['listing', 'ad', 'classified'], 'buy-sell' => ['buysell', 'buy_sell', 'buy_sell_advert'],
            'featured' => ['featured', 'featured_advert'], 'sponsored' => ['sponsored', 'sponsored_advert'],
            'promoted' => ['promoted', 'promoted_advert'], 'banners' => ['banner', 'banner_advert', 'banner_ad'],
            'vehicles' => ['vehicle', 'vehicle_advert'], 'properties' => ['property', 'property_advert'],
            'books' => ['book_advert', 'book_promotion'], 'services' => ['service_promotion', 'service_advert'],
            'jobs' => ['job_promotion', 'job_listing'], 'images' => ['image_advert', 'image_promotion'],
        ];
        $totals = [];
        foreach (array_unique(array_merge([$type], $aliases[$type] ?? [])) as $alias) {
            foreach ($this->verifiedSpend[$alias.':'.$id] ?? [] as $payment) {
                $currency = strtoupper($payment->currency);
                $totals[$currency] = ($totals[$currency] ?? 0) + (float) $payment->amount;
            }
        }
        return collect($totals)->map(fn ($amount, $currency) => ['currency' => $currency, 'amount' => round($amount, 2)])->values()->all();
    }

    private function promotionTier(string $type, array $row, ?array $promotion): string
    {
        foreach (['sponsored', 'featured', 'promoted'] as $tier) {
            if (!empty($row['is_'.$tier])) return $tier;
        }
        $raw = strtolower((string) ($row['upsell_tier'] ?? $row['promotion_tier'] ?? $row['promotion_type'] ?? $row['advert_type'] ?? ''));
        if (in_array($raw, ['paid', 'promoted', 'featured', 'sponsored'], true)) return $raw;
        $aliases = ['plus' => 'paid', 'premium' => 'sponsored', 'promoted_basic' => 'promoted', 'promoted_plus' => 'featured', 'promoted_premium' => 'sponsored', 'network_wide_boost' => 'sponsored', 'network_boost' => 'sponsored'];
        if (isset($aliases[$raw])) return $aliases[$raw];
        if ($promotion) return strtolower($promotion['label']);
        return in_array($type, ['promoted', 'featured', 'sponsored'], true) ? $type : ((!empty($row['is_paid']) || !empty($this->spendFor($type, (string) ($row[self::SOURCES[$type]['pk']] ?? '')))) ? 'paid' : 'free');
    }

    private function mapRow(string $type, array $source, array $row): array
    {
        $table = $source['table'];
        $id = $row[$source['pk']] ?? null;
        $now = CarbonImmutable::now();

        $expiresAt = $this->firstDate($row, $source['expires'] ?? []);
        $promotion = $this->activePromotion($row, $source['promotions'] ?? []);

        $status = strtolower((string) ($this->firstValue($row, $type === 'images' ? ['verification_status'] : ['status', 'approval_status']) ?? ''));
        $payment = strtolower((string) ($this->firstValue($row, $source['payment'] ?? []) ?? ''));
        $activeFlag = $this->firstValue($row, $source['active_flag'] ?? []);

        $state = 'active';
        if (in_array($status, self::REJECTED_STATUSES, true)) {
            $state = 'rejected';
        } elseif ($status === 'sold' || ($row['sale_status'] ?? null) === 'sold' || isset($this->soldKeys()["{$type}:{$id}"])) {
            $state = 'sold';
        } elseif (($expiresAt && $expiresAt->lt($now)) || $status === 'expired' || ! empty($row['expired_at'])) {
            $state = 'expired';
        } elseif (in_array($status, self::PENDING_STATUSES, true) || in_array($payment, ['pending', 'unpaid', 'failed'], true)) {
            $state = 'pending';
        } elseif (in_array($status, self::PAUSED_STATUSES, true) || ($activeFlag !== null && ! (bool) $activeFlag)) {
            $state = 'paused';
        }

        $daysLeft = $expiresAt && $expiresAt->gte($now) ? (int) $now->startOfDay()->diffInDays($expiresAt->startOfDay()) : null;
        $promoDaysLeft = $promotion ? (int) $now->startOfDay()->diffInDays($promotion['ends_at']->startOfDay()) : null;
        $expiringSoon = $state === 'active' && (
            ($daysLeft !== null && $daysLeft <= self::EXPIRING_DAYS)
            || ($promoDaysLeft !== null && $promoDaysLeft <= self::EXPIRING_DAYS)
        );

        $stats = [];
        foreach ($source['stats'] ?? [] as $key => $candidates) {
            $value = $this->firstValue($row, $candidates);
            if ($value !== null) {
                $stats[$key] = (int) $value;
            }
        }
        if ($shares = $this->shareCounts()["{$type}:{$id}"] ?? 0) {
            $stats['shares'] = $shares;
        }

        $slug = $row['slug'] ?? null;
        $viewPath = $source['view'] ?? null;
        if ($viewPath && str_contains($viewPath, '{slug}') && ! $slug) {
            $viewPath = null;
        }
        if ($viewPath) {
            $viewPath = str_replace(['{id}', '{slug}'], [(string) $id, (string) $slug], $viewPath);
        }

        $spend = $this->spendFor($type, (string) $id);
        $canPause = ! empty($source['pause']) && in_array($state, ['active', 'paused'], true);

        return [
            'key' => "{$type}:{$id}",
            'id' => $id,
            'type' => $type,
            'type_label' => $source['label'],
            'description' => $type === 'ads' ? ($row['description'] ?? '') : null,
            'title' => $this->firstValue($row, $source['title']) ?: $source['label'].' #'.$id,
            'image' => $this->imageFrom($this->firstValue($row, $source['image'] ?? [])),
            'state' => $state,
            'status_raw' => $status ?: null,
            'advert_type' => $row['advert_type'] ?? null,
            'promotion_tier' => $this->promotionTier($type, $row, $promotion),
            'verified_spend' => $spend,
            'advert_invoice_amount' => $this->firstValue($row, ['sponsorship_price', 'upsell_price', 'promotion_price', 'premium_fee_paid']),
            'advert_invoice_currency' => $row['promotion_currency'] ?? (count($spend) === 1 ? $spend[0]['currency'] : null),
            'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
            'expires_at' => $expiresAt?->toDateString(),
            'days_left' => $daysLeft,
            'promotion' => $promotion ? [
                'label' => $promotion['label'],
                'ends_at' => $promotion['ends_at']->toDateString(),
                'days_left' => $promoDaysLeft,
            ] : null,
            'expiring_soon' => $expiringSoon,
            'price' => is_numeric($price = $this->firstValue($row, ['price', 'sale_price', 'asking_price', 'starting_price', 'amount'])) ? (float) $price : null,
            'currency' => $this->firstValue($row, ['currency']) ?: null,
            'stats' => $stats,
            'view_path' => $viewPath,
            'manage_path' => ($source['manage_path'] ?? '/dashboard?tab='.$source['tab'].'&sub=table').'&owned=1',
            'can_pause' => $canPause,
            'can_renew' => $state === 'expired' && ! empty($row['expired_at']) && AdvertExpiryService::rule($type) !== null,
            'can_mark_sold' => in_array($type, self::SELLABLE_TYPES, true) && in_array($state, ['active', 'paused', 'expired'], true),
        ];
    }

    /** Owner-marked sales (advert_sales); loaded once per request. */
    private function soldKeys(): array
    {
        if ($this->soldKeys !== null) {
            return $this->soldKeys;
        }
        $this->soldKeys = [];
        if (Schema::hasTable('advert_sales')) {
            DB::table('advert_sales')->where('customer_id', $this->customerId)
                ->get(['advert_type', 'advert_id'])
                ->each(function ($r) {
                    $this->soldKeys["{$r->advert_type}:{$r->advert_id}"] = true;
                });
        }

        return $this->soldKeys;
    }

    /** Shares of every advert, loaded once per request (shares are counted per advert, not per owner). */
    private function shareCounts(): array
    {
        if ($this->shareCounts !== null) {
            return $this->shareCounts;
        }
        $this->shareCounts = [];
        if (Schema::hasTable('advert_shares')) {
            DB::table('advert_shares')
                ->selectRaw('advert_type, advert_id, COUNT(*) as total')
                ->groupBy('advert_type', 'advert_id')
                ->get()
                ->each(function ($r) {
                    $this->shareCounts["{$r->advert_type}:{$r->advert_id}"] = (int) $r->total;
                });
        }

        return $this->shareCounts;
    }

    /** One owned advert row by type and id, or null. */
    public function find(string $type, string $id): ?array
    {
        $source = self::SOURCES[$type] ?? null;
        if (! $source || ! Schema::hasTable($source['table'])) {
            return null;
        }
        $query = $this->ownedQuery($type, $source);
        $row = $query?->where($source['pk'], $id)->first();

        return $row ? $this->mapRow($type, $source, (array) $row) : null;
    }

    public static function sourceFor(string $type): ?array
    {
        return self::SOURCES[$type] ?? null;
    }

    private function columns(string $table): array
    {
        return $this->columnCache[$table] ??= Schema::getColumnListing($table);
    }

    private function firstValue(array $row, array $candidates)
    {
        foreach ($candidates as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null && $row[$column] !== '') {
                return $row[$column];
            }
        }

        return null;
    }

    private function firstDate(array $row, array $candidates): ?CarbonImmutable
    {
        foreach ($candidates as $column) {
            if (! empty($row[$column])) {
                try {
                    return CarbonImmutable::parse($row[$column]);
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    /** The promotion (featured / sponsored / premium…) that is still running and ends soonest. */
    private function activePromotion(array $row, array $promotions): ?array
    {
        $now = CarbonImmutable::now();
        $best = null;
        foreach ($promotions as $column => $label) {
            if (empty($row[$column])) {
                continue;
            }
            try {
                $endsAt = CarbonImmutable::parse($row[$column]);
            } catch (Throwable) {
                continue;
            }
            if ($endsAt->lt($now)) {
                continue;
            }
            if (! $best || $endsAt->lt($best['ends_at'])) {
                $best = ['label' => $label, 'ends_at' => $endsAt];
            }
        }

        return $best;
    }

    /** Image columns may hold a path, a URL, or a JSON array of either. */
    private function imageFrom($value): ?string
    {
        if (! $value) {
            return null;
        }
        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? ($decoded[0] ?? null) : null;
            if (is_array($value)) {
                $value = $value['url'] ?? $value['path'] ?? null;
            }
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
