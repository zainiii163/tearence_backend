<?php

namespace App\Services;

use App\Helpers\CommunityAuthHelper;
use App\Helpers\PlatformFeeHelper;
use App\Models\BusinessAdBudget;
use App\Models\BusinessFinanceEntry;
use App\Models\Customer;
use App\Models\TravelBooking;
use App\Support\MarketplaceCategoryMap;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Per-account financial dashboard.
 *
 * Pulls money in / money out for one customer from:
 *  - category_money_flows (marketplace seller earnings)
 *  - verified_payment_references (what the account paid WWA for adverts, upsells, plans)
 *  - business_finance_entries (manual income, expenses, off-platform ads, stock purchases)
 *  - sold / bought-for-resale prices on property and vehicle listings
 *  - confirmed resorts & travel bookings (travel_bookings)
 *
 * Amounts are summed as stored; there is no currency conversion.
 */
class BusinessFinanceService
{
    public const PERIODS = ['this_month', 'last_30_days', 'this_quarter', 'this_year', 'all_time'];

    /** Payments for goods/services bought on WWA — not advertising spend. */
    private const NON_ADVERT_PURCHASE_TYPES = [
        'buy_sell',
        'service_order',
        'store_order',
        'business_template',
        'business_tool',
        'donation',
        'funding_pledge',
        'book_purchase',
        'template_purchase',
    ];

    /** Order / payment statuses that count as a completed sale across the marketplace tables. */
    private const PAID_STATUSES = ['paid', 'completed', 'succeeded', 'confirmed', 'approved'];

    /** Statuses that void a sale or affiliate conversion. */
    private const VOID_STATUSES = ['cancelled', 'canceled', 'rejected', 'refunded', 'failed', 'declined'];

    /** Ledger categories whose seller rows are keyed by users.user_id rather than customer_id. */
    private const USERS_KEYED_CATEGORIES = ['services', 'books'];

    /** Listing tables that carry sale / resale tracking columns. */
    public const STOCK_TABLES = [
        'property' => 'properties',
        'vehicles' => 'vehicles',
    ];

    private Customer $customer;

    private int $customerId;

    private ?int $usersUserId;

    public function forCustomer(Customer $customer): self
    {
        $clone = clone $this;
        $clone->customer = $customer;
        $clone->customerId = (int) $customer->customer_id;
        $clone->usersUserId = CommunityAuthHelper::usersUserId($customer, false);

        return $clone;
    }

    public function isBusiness(): bool
    {
        return ($this->customer->user_type ?? 'basic') === 'business';
    }

    /**
     * Dashboard category for this account: explicit request value, else the signup business category.
     */
    public function resolveCategory(?string $requested): string
    {
        $candidate = strtolower(trim((string) $requested));
        if ($candidate !== '') {
            return $candidate;
        }

        $fromProfile = strtolower(trim((string) ($this->customer->business_category ?? '')));

        return $fromProfile !== '' ? $fromProfile : 'business';
    }

    public function exportTransactions(?string $requestedCategory, ?string $period): Collection
    {
        $period = in_array($period, self::PERIODS, true) ? $period : 'this_year';
        [$from, $to] = $this->periodRange($period);
        $rows = $this->isBusiness()
            ? $this->businessTransactions($this->resolveCategory($requestedCategory), $from)
            : $this->personalTransactions($from);

        return $rows->filter(fn ($t) => $this->inRange($t['date'], $from, $to))->sortByDesc('date')->values();
    }

    public function build(?string $requestedCategory, ?string $period): array
    {
        $category = $this->resolveCategory($requestedCategory);
        $period = in_array($period, self::PERIODS, true) ? $period : 'this_year';
        [$from, $to] = $this->periodRange($period);

        // Pull 12 months of history (or the period, if longer) once and slice it in PHP.
        $historyFrom = $from && $from->lt(now()->startOfMonth()->subMonths(11))
            ? $from
            : CarbonImmutable::now()->startOfMonth()->subMonths(11);
        $transactions = $this->isBusiness()
            ? $this->businessTransactions($category, $period === 'all_time' ? null : $historyFrom)
            : $this->personalTransactions($period === 'all_time' ? null : $historyFrom);

        $inPeriod = $transactions->filter(fn ($t) => $this->inRange($t['date'], $from, $to));
        $currency = $this->resolveCurrency($category, $transactions);

        $payload = [
            'account_type' => $this->isBusiness() ? 'business' : 'personal',
            'category' => $category,
            'category_label' => MarketplaceCategoryMap::LABELS[$category] ?? ucwords(str_replace('-', ' ', $category)),
            'period' => [
                'key' => $period,
                'from' => $from?->toDateString(),
                'to' => $to->toDateString(),
            ],
            'currency' => $currency,
            'summary' => $this->summarize($inPeriod),
            'budget' => $this->isBusiness() ? $this->budgetStatus($category, $transactions, $currency) : null,
            'monthly' => $this->monthlySeries($transactions),
            'spend_breakdown' => $this->spendBreakdown($inPeriod),
            'recent' => $inPeriod->sortByDesc('date')->take(12)->values()->all(),
            'metrics' => $this->isBusiness()
                ? $this->categoryMetrics($category, $from, $to, $inPeriod)
                : $this->personalMetrics($inPeriod),
            'stock' => $this->isBusiness() ? $this->stockListings($category) : null,
            'expense_groups' => $this->expenseGroups($category),
            'updated_at' => now()->toIso8601String(),
        ];

        return $payload;
    }

    // ------------------------------------------------------------------
    // Periods
    // ------------------------------------------------------------------

    /** @return array{0: ?CarbonImmutable, 1: CarbonImmutable} */
    public function periodRange(string $period): array
    {
        $now = CarbonImmutable::now();

        return match ($period) {
            'this_month' => [$now->startOfMonth(), $now->endOfDay()],
            'last_30_days' => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
            'this_quarter' => [$now->firstOfQuarter()->startOfDay(), $now->endOfDay()],
            'all_time' => [null, $now->endOfDay()],
            default => [$now->startOfYear(), $now->endOfDay()],
        };
    }

    private function inRange(?string $date, ?CarbonImmutable $from, CarbonImmutable $to): bool
    {
        if (! $date) {
            return false;
        }
        $d = CarbonImmutable::parse($date);

        return (! $from || $d->gte($from)) && $d->lte($to);
    }

    // ------------------------------------------------------------------
    // Transactions (normalised rows: date, kind, amount, label, group, source)
    // kind: income | ad_spend | expense | purchase
    // ------------------------------------------------------------------

    private function businessTransactions(string $category, ?CarbonImmutable $since): Collection
    {
        return collect()
            ->merge($this->ledgerEarnings($since))
            ->merge($this->advertPayments($since))
            ->merge($this->manualEntries($since))
            ->merge($this->stockMovements($since))
            ->merge($this->travelBookings($since))
            ->values();
    }

    private function personalTransactions(?CarbonImmutable $since): Collection
    {
        $rows = collect();
        if (! Schema::hasTable('verified_payment_references')) {
            return $rows->merge($this->manualEntries($since));
        }

        try {
            $payments = DB::table('verified_payment_references')
                ->where('user_id', $this->customerId)
                ->where('status', 'completed')
                ->when($since, fn ($q) => $q->where(DB::raw('COALESCE(verified_at, created_at)'), '>=', $since))
                ->get(['amount', 'currency', 'purchase_type', 'verified_at', 'created_at']);
        } catch (Throwable $e) {
            report($e);
            $payments = collect();
        }

        foreach ($payments as $p) {
            $isAdvert = ! in_array($p->purchase_type, self::NON_ADVERT_PURCHASE_TYPES, true);
            $categoryKey = MarketplaceCategoryMap::fromPurchaseType((string) $p->purchase_type);
            $rows->push($this->row(
                $p->verified_at ?? $p->created_at,
                $isAdvert ? 'ad_spend' : 'purchase',
                (float) $p->amount,
                $isAdvert ? 'Advert / upgrade payment' : 'Purchase on WWA',
                MarketplaceCategoryMap::label($categoryKey),
                'payment',
                $p->currency
            ));
        }

        return $rows->merge($this->manualEntries($since))->values();
    }

    private function ledgerEarnings(?CarbonImmutable $since): Collection
    {
        if (! Schema::hasTable('category_money_flows')) {
            return collect();
        }

        try {
            $flows = DB::table('category_money_flows')
                ->where('bucket', 'seller_payout')
                ->where('flow_subtype', 'seller_earning')
                // held = paid service orders still in progress; counted once released
                ->where('status', 'completed')
                ->where(function ($q) {
                    $q->where(function ($q2) {
                        $q2->whereNotIn('category_key', self::USERS_KEYED_CATEGORIES)
                            ->where('payee_user_id', $this->customerId);
                    });
                    if ($this->usersUserId) {
                        $q->orWhere(function ($q2) {
                            $q2->whereIn('category_key', self::USERS_KEYED_CATEGORIES)
                                ->where('payee_user_id', $this->usersUserId);
                        });
                    }
                })
                ->when($since, fn ($q) => $q->where('occurred_at', '>=', $since))
                ->get(['category_key', 'seller_amount', 'currency', 'description', 'occurred_at', 'created_at']);
        } catch (Throwable $e) {
            report($e);

            return collect();
        }

        return $flows->map(fn ($f) => $this->row(
            $f->occurred_at ?? $f->created_at,
            'income',
            (float) $f->seller_amount,
            $f->description ?: 'Marketplace sale',
            MarketplaceCategoryMap::label((string) $f->category_key),
            'marketplace',
            $f->currency
        ));
    }

    private function advertPayments(?CarbonImmutable $since): Collection
    {
        if (! Schema::hasTable('verified_payment_references')) {
            return collect();
        }

        try {
            $payments = DB::table('verified_payment_references')
                ->where('user_id', $this->customerId)
                ->where('status', 'completed')
                ->whereNotIn('purchase_type', self::NON_ADVERT_PURCHASE_TYPES)
                ->when($since, fn ($q) => $q->where(DB::raw('COALESCE(verified_at, created_at)'), '>=', $since))
                ->get(['amount', 'currency', 'purchase_type', 'verified_at', 'created_at']);
        } catch (Throwable $e) {
            report($e);

            return collect();
        }

        return $payments->map(function ($p) {
            $type = (string) $p->purchase_type;
            $label = $type === 'subscription'
                ? 'WWA subscription plan'
                : ucfirst(str_replace('_', ' ', $type)).' on WWA';

            return $this->row(
                $p->verified_at ?? $p->created_at,
                'ad_spend',
                (float) $p->amount,
                $label,
                'WWA adverts & upgrades',
                'payment',
                $p->currency
            );
        });
    }

    private function manualEntries(?CarbonImmutable $since): Collection
    {
        if (! Schema::hasTable('business_finance_entries')) {
            return collect();
        }

        return BusinessFinanceEntry::query()
            ->where('customer_id', $this->customerId)
            ->when($since, fn ($q) => $q->where('occurred_on', '>=', $since->toDateString()))
            ->get()
            ->map(fn (BusinessFinanceEntry $e) => $this->row(
                $e->occurred_on?->toDateString(),
                $e->entry_type,
                (float) $e->amount,
                $e->label,
                $e->group ?: $this->defaultGroup($e->entry_type),
                'manual',
                $e->currency,
                ['entry_id' => $e->id, 'notes' => $e->notes]
            ));
    }

    /** Sales and resale purchases recorded directly on property / vehicle listings. */
    private function stockMovements(?CarbonImmutable $since): Collection
    {
        $rows = collect();

        foreach (self::STOCK_TABLES as $categoryKey => $table) {
            if (! $this->hasStockColumns($table)) {
                continue;
            }

            try {
                $listings = $this->ownedListings($table)
                    ->where(function ($q) {
                        $q->whereNotNull('sold_at')->orWhereNotNull('purchased_at');
                    })
                    ->get(['id', 'title', 'currency', 'sale_status', 'sold_price', 'sold_at', 'acquired_for_resale', 'purchase_price', 'purchased_at']);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            $groupLabel = MarketplaceCategoryMap::label($categoryKey);
            foreach ($listings as $l) {
                $soldAfter = $l->sold_at && (! $since || CarbonImmutable::parse($l->sold_at)->gte($since));
                if ($soldAfter && in_array($l->sale_status, ['sold', 'let'], true) && (float) $l->sold_price > 0) {
                    $rows->push($this->row(
                        $l->sold_at,
                        'income',
                        (float) $l->sold_price,
                        ($l->sale_status === 'let' ? 'Let: ' : 'Sold: ').$l->title,
                        $groupLabel.' sales',
                        'listing',
                        $l->currency,
                        ['listing_type' => $categoryKey, 'listing_id' => $l->id]
                    ));
                }

                $boughtAfter = $l->purchased_at && (! $since || CarbonImmutable::parse($l->purchased_at)->gte($since));
                if ($boughtAfter && $l->acquired_for_resale && (float) $l->purchase_price > 0) {
                    $rows->push($this->row(
                        $l->purchased_at,
                        'purchase',
                        (float) $l->purchase_price,
                        'Bought for resale: '.$l->title,
                        'Stock bought for resale',
                        'listing',
                        $l->currency,
                        ['listing_type' => $categoryKey, 'listing_id' => $l->id]
                    ));
                }
            }
        }

        return $rows;
    }

    /** Confirmed / completed resorts & travel bookings, counted from the day the business confirmed them. */
    private function travelBookings(?CarbonImmutable $since): Collection
    {
        if (! Schema::hasTable('travel_bookings') || ! Schema::hasTable('resorts_travel_adverts')) {
            return collect();
        }

        try {
            $bookings = DB::table('travel_bookings as b')
                ->join('resorts_travel_adverts as a', 'a.id', '=', 'b.advert_id')
                ->where('a.user_id', $this->customerId)
                ->whereIn('b.status', TravelBooking::EARNING_STATUSES)
                ->when($since, fn ($q) => $q->where(DB::raw('COALESCE(b.responded_at, b.created_at)'), '>=', $since))
                ->get(['b.id', DB::raw('COALESCE(b.responded_at, b.created_at) as booked_at'), 'b.total_price', 'b.currency', 'b.guest_name', 'b.option_label', 'a.id as listing_id', 'a.title']);
        } catch (Throwable $e) {
            report($e);

            return collect();
        }

        return $bookings->map(fn ($b) => $this->row(
            $b->booked_at,
            'income',
            (float) $b->total_price,
            'Booking: '.trim(($b->option_label ? $b->option_label.', ' : '').$b->title).' ('.$b->guest_name.')',
            'Resorts & Travel bookings',
            'booking',
            $b->currency,
            ['listing_type' => 'resorts', 'listing_id' => $b->listing_id, 'booking_id' => $b->id]
        ));
    }

    private function row($date, string $kind, float $amount, string $label, string $group, string $source, ?string $currency, array $extra = []): array
    {
        return array_merge([
            'date' => $date ? Carbon::parse($date)->toDateString() : null,
            'kind' => $kind,
            'amount' => round($amount, 2),
            'currency' => $currency ?: null,
            'label' => $label,
            'group' => $group,
            'source' => $source,
        ], $extra);
    }

    private function defaultGroup(string $kind): string
    {
        return match ($kind) {
            'income' => 'Other income',
            'ad_spend' => 'Advertising elsewhere',
            'purchase' => 'Stock purchases',
            default => 'General expenses',
        };
    }

    // ------------------------------------------------------------------
    // Aggregates
    // ------------------------------------------------------------------

    private function summarize(Collection $rows): array
    {
        $sum = fn (string $kind) => round((float) $rows->where('kind', $kind)->sum('amount'), 2);

        $income = $sum('income');
        $adSpend = $sum('ad_spend');
        $expenses = $sum('expense');
        $purchases = $sum('purchase');

        return [
            'income' => $income,
            'ad_spend' => $adSpend,
            'expenses' => $expenses,
            'purchases' => $purchases,
            'total_out' => round($adSpend + $expenses + $purchases, 2),
            'net' => round($income - $adSpend - $expenses - $purchases, 2),
        ];
    }

    private function monthlySeries(Collection $rows): array
    {
        $months = collect(range(11, 0))->map(fn ($i) => CarbonImmutable::now()->startOfMonth()->subMonths($i));

        return $months->map(function (CarbonImmutable $month) use ($rows) {
            $key = $month->format('Y-m');
            $monthRows = $rows->filter(fn ($r) => $r['date'] && str_starts_with($r['date'], $key));

            return [
                'month' => $key,
                'label' => $month->format('M'),
                'income' => round((float) $monthRows->where('kind', 'income')->sum('amount'), 2),
                'ad_spend' => round((float) $monthRows->where('kind', 'ad_spend')->sum('amount'), 2),
                'expenses' => round((float) $monthRows->whereIn('kind', ['expense', 'purchase'])->sum('amount'), 2),
            ];
        })->values()->all();
    }

    private function spendBreakdown(Collection $rows): array
    {
        return $rows
            ->whereIn('kind', ['ad_spend', 'expense', 'purchase'])
            ->groupBy('group')
            ->map(fn (Collection $g, $group) => [
                'group' => $group,
                'amount' => round((float) $g->sum('amount'), 2),
                'count' => $g->count(),
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    private function resolveCurrency(string $category, Collection $rows): string
    {
        $budgetCurrency = Schema::hasTable('business_ad_budgets')
            ? BusinessAdBudget::where('customer_id', $this->customerId)->where('category_key', $category)->value('currency')
            : null;
        if ($budgetCurrency) {
            return strtoupper($budgetCurrency);
        }

        $mostUsed = $rows->pluck('currency')->filter()->countBy()->sortDesc()->keys()->first();

        return strtoupper($mostUsed ?: 'USD');
    }

    private function budgetStatus(string $category, Collection $rows, string $currency): array
    {
        $budget = Schema::hasTable('business_ad_budgets')
            ? BusinessAdBudget::where('customer_id', $this->customerId)->where('category_key', $category)->first()
            : null;

        $monthKey = now()->format('Y-m');
        $spentThisMonth = round((float) $rows
            ->where('kind', 'ad_spend')
            ->filter(fn ($r) => $r['date'] && str_starts_with($r['date'], $monthKey))
            ->sum('amount'), 2);

        $amount = $budget ? (float) $budget->monthly_amount : 0.0;

        return [
            'monthly_amount' => round($amount, 2),
            'currency' => $budget?->currency ?: $currency,
            'spent_this_month' => $spentThisMonth,
            'remaining' => round(max($amount - $spentThisMonth, 0), 2),
            'used_percent' => $amount > 0 ? (int) round(min($spentThisMonth / $amount, 9.99) * 100) : null,
            'is_set' => (bool) $budget,
        ];
    }

    // ------------------------------------------------------------------
    // Category-specific metrics
    // ------------------------------------------------------------------

    private function categoryMetrics(string $category, ?CarbonImmutable $from, CarbonImmutable $to, Collection $inPeriod): array
    {
        try {
            $metrics = match ($category) {
                'property' => $this->propertyMetrics($from, $to),
                'vehicles' => $this->vehicleMetrics($from, $to),
                'buy-sell', 'classifieds' => $this->buySellMetrics($from, $to),
                'services' => $this->serviceMetrics($from, $to),
                'books' => $this->bookMetrics($from, $to),
                'jobs' => $this->jobMetrics($from, $to, $inPeriod),
                'stores' => $this->storeMetrics($from, $to),
                'software' => $this->templateMetrics($from, $to),
                'images' => $this->imageMetrics($from, $to),
                'events' => $this->eventMetrics($inPeriod),
                'resorts' => $this->resortMetrics($from, $to),
                'funding', 'investment' => $this->fundingMetrics($from, $to, $category === 'investment'),
                'donations' => $this->donationMetrics($from, $to),
                'affiliate' => $this->affiliateMetrics($from, $to),
                'adverts' => $this->campaignMetrics($inPeriod),
                default => [],
            };
        } catch (Throwable $e) {
            report($e);
            $metrics = [];
        }

        if ($metrics === []) {
            $metrics = $this->genericMetrics($inPeriod);
        }

        return $metrics;
    }

    private function metric(string $key, string $label, $value, string $format = 'count', ?string $hint = null): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $format === 'money' ? round((float) $value, 2) : (int) $value,
            'format' => $format,
            'hint' => $hint,
        ];
    }

    private function propertyMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('properties')) {
            return [];
        }

        $base = fn () => $this->ownedListings('properties');
        $tracked = $this->hasStockColumns('properties');
        $saleCategories = ['buy', 'auction', 'invest'];
        $rentCategories = ['rent', 'lease'];

        $forSale = $base()->whereIn('category', $saleCategories);
        $toLet = $base()->whereIn('category', $rentCategories);
        if ($tracked) {
            $forSale->whereIn('sale_status', ['available', 'under_offer']);
            $toLet->whereNotIn('sale_status', ['sold', 'let']);
        }

        $metrics = [
            $this->metric('for_sale', 'Properties for sale', (clone $forSale)->count(), 'count', 'Listed and not yet sold'),
            $this->metric('stock_value', 'Value for sale', (clone $forSale)->sum('price'), 'money', 'Total asking price'),
            $this->metric('to_let', 'Properties to let', (clone $toLet)->count(), 'count', 'Rent & lease listings'),
        ];

        if ($tracked) {
            $soldInPeriod = $base()->where('sale_status', 'sold')
                ->when($from, fn ($q) => $q->where('sold_at', '>=', $from->toDateString()))
                ->where('sold_at', '<=', $to->toDateString());
            $resaleSold = (clone $soldInPeriod)->where('acquired_for_resale', true)
                ->whereNotNull('purchase_price')->whereNotNull('sold_price');
            $boughtInPeriod = $base()->where('acquired_for_resale', true)
                ->when($from, fn ($q) => $q->where('purchased_at', '>=', $from->toDateString()))
                ->where('purchased_at', '<=', $to->toDateString());

            array_push(
                $metrics,
                $this->metric('under_offer', 'Under offer', $base()->where('sale_status', 'under_offer')->count()),
                $this->metric('sold', 'Properties sold', (clone $soldInPeriod)->count(), 'count', 'In this period'),
                $this->metric('sold_value', 'Sales value', (clone $soldInPeriod)->sum('sold_price'), 'money', 'Agreed sale prices'),
                $this->metric('bought_for_resale', 'Bought for resale', (clone $boughtInPeriod)->count(), 'count', 'In this period'),
                $this->metric('resale_cost', 'Resale purchase cost', (clone $boughtInPeriod)->sum('purchase_price'), 'money'),
                $this->metric('resale_profit', 'Profit on resales', (float) (clone $resaleSold)->sum(DB::raw('sold_price - purchase_price')), 'money', 'Sold price minus purchase price'),
                $this->metric('resale_in_stock', 'Resale stock held', $base()->where('acquired_for_resale', true)->whereNotIn('sale_status', ['sold', 'let'])->count()),
                $this->stockAtCost($base())
            );
        }

        $metrics[] = $this->metric('enquiries', 'Enquiries', $base()->sum('enquiries'), 'count', 'All listings');

        return $metrics;
    }

    private function vehicleMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('vehicles')) {
            return [];
        }

        $base = fn () => $this->ownedListings('vehicles');
        $tracked = $this->hasStockColumns('vehicles');

        $forSale = $base()->where('advert_type', 'sale');
        if ($tracked) {
            $forSale->whereIn('sale_status', ['available', 'under_offer']);
        }

        $metrics = [
            $this->metric('for_sale', 'Vehicles for sale', (clone $forSale)->count(), 'count', 'Listed and not yet sold'),
            $this->metric('stock_value', 'Stock value', (clone $forSale)->sum('price'), 'money', 'Total asking price'),
            $this->metric('for_hire', 'Hire & lease fleet', $base()->whereIn('advert_type', ['hire', 'lease', 'transport_service'])->count()),
        ];

        if (Schema::hasColumn('vehicles', 'fleet_status')) {
            $metrics[] = $this->metric('on_hire', 'Currently on hire', $base()->whereIn('fleet_status', ['in_service', 'on_hire', 'hired', 'rented', 'booked'])->count());
        }

        if ($tracked) {
            $soldInPeriod = $base()->where('sale_status', 'sold')
                ->when($from, fn ($q) => $q->where('sold_at', '>=', $from->toDateString()))
                ->where('sold_at', '<=', $to->toDateString());
            $boughtInPeriod = $base()->where('acquired_for_resale', true)
                ->when($from, fn ($q) => $q->where('purchased_at', '>=', $from->toDateString()))
                ->where('purchased_at', '<=', $to->toDateString());
            $resaleSold = (clone $soldInPeriod)->where('acquired_for_resale', true)
                ->whereNotNull('purchase_price')->whereNotNull('sold_price');

            array_push(
                $metrics,
                $this->metric('sold', 'Vehicles sold', (clone $soldInPeriod)->count(), 'count', 'In this period'),
                $this->metric('sold_value', 'Sales value', (clone $soldInPeriod)->sum('sold_price'), 'money'),
                $this->metric('bought_for_resale', 'Bought for resale', (clone $boughtInPeriod)->count(), 'count', 'In this period'),
                $this->metric('resale_cost', 'Resale purchase cost', (clone $boughtInPeriod)->sum('purchase_price'), 'money'),
                $this->metric('resale_profit', 'Profit on resales', (float) (clone $resaleSold)->sum(DB::raw('sold_price - purchase_price')), 'money', 'Sold price minus purchase price'),
                $this->metric('resale_in_stock', 'Resale stock held', $base()->where('acquired_for_resale', true)->where('sale_status', '!=', 'sold')->count()),
                $this->stockAtCost($base())
            );
        }

        $metrics[] = $this->metric('enquiries', 'Enquiries', $base()->sum('enquiries'));

        return $metrics;
    }

    /** What the account paid for resale stock it still holds: explains a negative net while stock is unsold. */
    private function stockAtCost($listings): array
    {
        $held = $listings->where('acquired_for_resale', true)->whereNotIn('sale_status', ['sold', 'let']);

        return $this->metric('stock_cost', 'Stock at cost', $held->sum('purchase_price'), 'money', 'Paid for stock not yet sold');
    }

    private function buySellMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $metrics = [];
        $table = Schema::hasTable('buysell_adverts') ? 'buysell_adverts' : (Schema::hasTable('buy_sell_adverts') ? 'buy_sell_adverts' : null);
        if ($table) {
            $base = fn () => $this->ownedListings($table);
            $metrics[] = $this->metric('active', 'Items for sale', $base()->where('status', 'active')->count());
            $metrics[] = $this->metric('stock_value', 'Value for sale', $base()->where('status', 'active')->sum('price'), 'money', 'Total asking price');
            $metrics[] = $this->metric('sold_listings', 'Items marked sold', $base()->where('status', 'sold')->count());
        }

        if (Schema::hasTable('buy_sell_purchases')) {
            $sales = DB::table('buy_sell_purchases')
                ->where('seller_id', $this->customerId)
                ->where('payment_status', 'completed')
                ->when($from, fn ($q) => $q->where(DB::raw('COALESCE(paid_at, created_at)'), '>=', $from))
                ->where(DB::raw('COALESCE(paid_at, created_at)'), '<=', $to);
            $metrics[] = $this->metric('orders', 'Paid orders', (clone $sales)->count(), 'count', 'In this period');
            $metrics[] = $this->metric('earnings', 'Your earnings', (clone $sales)->sum('seller_amount'), 'money', 'After platform fee');
            $metrics[] = $this->metric('fees', 'Platform fees', (clone $sales)->sum('platform_fee'), 'money');
        }

        return $metrics;
    }

    /** Freelance services: paid orders, WWA's admin fee, and money held until each order is completed. */
    private function serviceMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! $this->usersUserId) {
            return [];
        }

        $metrics = [];
        if (Schema::hasTable('services')) {
            $metrics[] = $this->metric('active', 'Active services', DB::table('services')->where('user_id', $this->usersUserId)->where('status', 'active')->count());
        }

        if (Schema::hasTable('service_orders')) {
            $orders = fn () => DB::table('service_orders')->where('seller_id', $this->usersUserId);
            $completed = $orders()->where('status', 'completed')
                ->when($from, fn ($q) => $q->where(DB::raw('COALESCE(completed_at, created_at)'), '>=', $from))
                ->where(DB::raw('COALESCE(completed_at, created_at)'), '<=', $to);
            $inWork = fn () => $orders()->where('payment_status', 'paid')->whereIn('status', ['pending', 'in_progress']);

            array_push(
                $metrics,
                $this->metric('awaiting_payment', 'Awaiting client payment', $orders()->where('status', 'pending')->where('payment_status', '!=', 'paid')->count()),
                $this->metric('open_orders', 'Orders in progress', $inWork()->count(), 'count', 'Paid, not yet completed'),
                $this->metric('held', 'Held until completed', $inWork()->sum('seller_amount'), 'money', 'Released when you complete the order'),
                $this->metric('completed', 'Completed orders', (clone $completed)->count(), 'count', 'In this period'),
                $this->metric('gross_sales', 'Gross sales', (clone $completed)->sum('total_price'), 'money', 'What clients paid'),
                $this->metric('fees', 'Admin fee ('.rtrim(rtrim(number_format(PlatformFeeHelper::percent('services'), 2), '0'), '.').'%)', (clone $completed)->sum('platform_fee'), 'money'),
                $this->metric('earnings', 'Your earnings', (clone $completed)->sum('seller_amount'), 'money', 'After admin fee')
            );
        }

        return $metrics;
    }

    /** Books and book sales are keyed by users.user_id (books.user_id, book_advert_purchases.seller_id). */
    private function bookMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! $this->usersUserId) {
            return [];
        }

        $metrics = [];
        if (Schema::hasTable('books')) {
            $listed = fn () => DB::table('books')->where('user_id', $this->usersUserId)->where('status', 'active');
            $metrics[] = $this->metric('active', 'Books listed', $listed()->count());
            $metrics[] = $this->metric('stock_value', 'Catalogue value', $listed()->where('is_free', false)->sum('price'), 'money', 'Total cover price');
        }

        if (Schema::hasTable('book_advert_purchases')) {
            $sales = DB::table('book_advert_purchases')
                ->where('seller_id', $this->usersUserId)
                ->whereIn('payment_status', self::PAID_STATUSES);
            array_push($metrics, ...$this->salesMetrics($sales, $from, $to, 'created_at', 'Copies sold', 'price_paid', earningsColumn: 'seller_amount', feeColumn: 'platform_fee'));
        }

        return $metrics;
    }

    private function storeMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('customer_store')) {
            return [];
        }

        $storeIds = DB::table('customer_store')->where('customer_id', $this->customerId)->pluck('store_id');
        if ($storeIds->isEmpty()) {
            return [];
        }

        $metrics = [];
        if (Schema::hasTable('store_products')) {
            $products = fn () => DB::table('store_products')->whereIn('store_id', $storeIds)->where('is_active', true);
            array_push(
                $metrics,
                $this->metric('products', 'Products listed', $products()->count()),
                $this->metric('units', 'Units in stock', $products()->sum('stock')),
                $this->metric('stock_value', 'Stock value', (float) $products()->sum(DB::raw('price * COALESCE(stock, 0)')), 'money', 'Price × units in stock'),
                $this->metric('out_of_stock', 'Out of stock', $products()->where('stock', '<=', 0)->count(), 'count', 'Products to restock')
            );
        }

        if (Schema::hasTable('store_orders')) {
            $orders = DB::table('store_orders')->whereIn('store_id', $storeIds)->whereIn('payment_status', self::PAID_STATUSES);
            array_push($metrics, ...$this->salesMetrics($orders, $from, $to, 'created_at', 'Paid orders', 'amount', earningsColumn: 'seller_amount', feeColumn: 'platform_fee'));
        }

        return $metrics;
    }

    /** Software & templates dashboard: business_templates owned by the account. */
    private function templateMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('business_templates')) {
            return [];
        }

        $owned = fn () => DB::table('business_templates')->where('user_id', $this->customerId);
        $metrics = [
            $this->metric('active', 'Products listed', $owned()->where('status', 'active')->count()),
            $this->metric('stock_value', 'Catalogue value', $owned()->where('status', 'active')->sum('price'), 'money', 'Total list price'),
            $this->metric('sold_outright', 'Sold outright', $owned()->where('status', 'sold')->count(), 'count', 'One-off sales'),
        ];

        if (Schema::hasTable('template_purchases')) {
            $sales = DB::table('template_purchases as tp')
                ->join('business_templates as t', 't.id', '=', 'tp.business_template_id')
                ->where('t.user_id', $this->customerId)
                ->whereIn('tp.payment_status', self::PAID_STATUSES);
            array_push($metrics, ...$this->salesMetrics($sales, $from, $to, DB::raw('COALESCE(tp.paid_at, tp.created_at)'), 'Copies sold', 'tp.price_paid', earningsColumn: 'tp.seller_amount', feeColumn: 'tp.platform_fee'));
        }

        return $metrics;
    }

    private function imageMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('images_adverts')) {
            return [];
        }

        $owned = fn () => DB::table('images_adverts')->where('user_id', (int) ($this->usersUserId ?? 0))->where('is_active', true);
        $metrics = [
            $this->metric('active', 'Images listed', $owned()->count()),
            $this->metric('downloads', 'Downloads', $owned()->sum('downloads_count'), 'count', 'All time'),
        ];

        if (Schema::hasTable('image_advert_purchases')) {
            $sales = DB::table('image_advert_purchases')
                ->where('seller_id', $this->customerId)
                ->whereIn('payment_status', self::PAID_STATUSES);
            array_push($metrics, ...$this->salesMetrics($sales, $from, $to, 'created_at', 'Licences sold', 'price_paid', earningsColumn: 'seller_amount', feeColumn: 'platform_fee'));
        }

        return $metrics;
    }

    /** No ticketing table yet: capacity comes from listings, income from the ledger and manual entries. */
    private function eventMetrics(Collection $inPeriod): array
    {
        if (! Schema::hasTable('events_venues_adverts')) {
            return [];
        }

        $live = fn () => DB::table('events_venues_adverts')->where('user_id', $this->customerId)->where('is_active', true);
        $upcomingPaid = fn () => $live()->whereDate('event_date', '>=', now()->toDateString())
            ->where('free_event', false)->where('ticket_price', '>', 0);

        return [
            $this->metric('active', 'Live listings', $live()->count()),
            $this->metric('upcoming', 'Upcoming events', $live()->whereDate('event_date', '>=', now()->toDateString())->count()),
            $this->metric('capacity', 'Tickets on offer', $upcomingPaid()->sum('capacity'), 'count', 'Capacity of upcoming paid events'),
            $this->metric('ticket_value', 'Ticket value', (float) $upcomingPaid()->sum(DB::raw('ticket_price * COALESCE(capacity, 0)')), 'money', 'If every ticket sells'),
            $this->metric('income', 'Ticket & booking income', $inPeriod->where('kind', 'income')->sum('amount'), 'money', 'In this period'),
            $this->metric('enquiries', 'Enquiries', $live()->sum('enquiries_count')),
        ];
    }

    private function resortMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('resorts_travel_adverts')) {
            return [];
        }

        $owned = fn () => $this->ownedListings('resorts_travel_adverts');
        $metrics = [
            $this->metric('active', 'Live listings', $owned()->where('is_active', true)->count()),
            $this->metric('guest_capacity', 'Guest capacity', $owned()->where('is_active', true)->sum('guest_capacity'), 'count', 'Across live listings'),
        ];

        if (Schema::hasTable('travel_bookings')) {
            $all = fn () => DB::table('travel_bookings as b')
                ->join('resorts_travel_adverts as a', 'a.id', '=', 'b.advert_id')
                ->where('a.user_id', $this->customerId);
            $earning = $all()->whereIn('b.status', TravelBooking::EARNING_STATUSES);
            $pending = $all()->where('b.status', 'pending');

            array_push($metrics, ...$this->salesMetrics($earning, $from, $to, DB::raw('COALESCE(b.responded_at, b.created_at)'), 'Confirmed bookings', 'b.total_price', 'Booking value'));
            array_push(
                $metrics,
                $this->metric('pending', 'Requests to answer', (clone $pending)->count(), 'count', 'Waiting for you to confirm'),
                $this->metric('pending_value', 'Value of requests', (clone $pending)->sum('b.total_price'), 'money', 'If you confirm them all'),
                $this->metric('upcoming', 'Upcoming stays & trips', $all()->where('b.status', 'confirmed')->whereDate('b.start_date', '>=', now()->toDateString())->count(), 'count', 'Confirmed')
            );
        }

        return $metrics;
    }

    private function fundingMetrics(?CarbonImmutable $from, CarbonImmutable $to, bool $investment): array
    {
        if (! Schema::hasTable('funding_projects')) {
            return [];
        }

        $projects = fn () => DB::table('funding_projects')->where('customer_id', $this->customerId);
        $metrics = [
            $this->metric('active', $investment ? 'Live opportunities' : 'Live campaigns', $projects()->where('is_active', true)->count()),
            $this->metric('goal', $investment ? 'Total being raised' : 'Funding goals', $projects()->where('is_active', true)->sum('funding_goal'), 'money'),
            $this->metric('released', 'Paid out to you', $projects()->sum('funds_released_amount'), 'money', 'Released from escrow'),
        ];

        if (Schema::hasTable('funding_pledges')) {
            $pledges = DB::table('funding_pledges as p')
                ->join('funding_projects as f', 'f.id', '=', 'p.funding_project_id')
                ->where('f.customer_id', $this->customerId)
                ->whereIn('p.status', self::PAID_STATUSES);
            array_push($metrics, ...$this->salesMetrics($pledges, $from, $to, DB::raw('COALESCE(p.completed_at, p.created_at)'), $investment ? 'Investments' : 'Pledges', 'p.amount', 'Raised'));
            $metrics[] = $this->metric('escrow', 'Held in escrow', (clone $pledges)->where('p.escrow_status', 'held')->sum('p.amount'), 'money', 'Released when the goal is met');
            $metrics[] = $this->metric('backers', $investment ? 'Investors' : 'Backers', (clone $pledges)->distinct()->count('p.customer_id'), 'count', 'All time');
        }

        return $metrics;
    }

    private function donationMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('donations')) {
            return [];
        }

        $appeals = fn () => DB::table('donations')->where('user_id', $this->customerId);
        $metrics = [
            $this->metric('active', 'Live appeals', $appeals()->where('is_active', true)->count()),
            $this->metric('goal', 'Appeal targets', $appeals()->where('is_active', true)->sum('goal_amount'), 'money'),
            $this->metric('raised_total', 'Raised to date', $appeals()->sum('current_amount'), 'money', 'All time'),
        ];

        if (Schema::hasTable('donation_contributions')) {
            $gifts = DB::table('donation_contributions as c')
                ->join('donations as d', 'd.id', '=', 'c.donation_id')
                ->where('d.user_id', $this->customerId)
                ->whereIn('c.payment_status', self::PAID_STATUSES);
            array_push($metrics, ...$this->salesMetrics($gifts, $from, $to, 'c.created_at', 'Donations received', 'c.amount', 'Donated'));
        }

        return $metrics;
    }

    /** Sales promoters brought in through hop links, and the commission the business owes them. */
    private function affiliateMetrics(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('business_affiliate_offers')) {
            return [];
        }

        $metrics = [
            $this->metric('active', 'Offers live', DB::table('business_affiliate_offers')->where('user_id', $this->customerId)->where('is_active', true)->count()),
        ];

        if (Schema::hasTable('affiliate_hop_conversions')) {
            $sales = DB::table('affiliate_hop_conversions as c')
                ->join('business_affiliate_offers as o', 'o.id', '=', 'c.business_affiliate_offer_id')
                ->where('o.user_id', $this->customerId)
                ->whereNotIn('c.status', self::VOID_STATUSES)
                ->when($from, fn ($q) => $q->where('c.created_at', '>=', $from))
                ->where('c.created_at', '<=', $to);
            $value = (float) (clone $sales)->sum('c.sale_amount');
            $commission = (float) (clone $sales)->sum('c.commission_amount');

            array_push(
                $metrics,
                $this->metric('sales_count', 'Affiliate sales', (clone $sales)->count(), 'count', 'In this period'),
                $this->metric('gross_sales', 'Sales value', $value, 'money'),
                $this->metric('commission', 'Commission to promoters', $commission, 'money', 'You pay this'),
                $this->metric('net', 'Kept after commission', $value - $commission, 'money')
            );
        }

        return $metrics;
    }

    /** Paid advert campaigns (sponsored, promoted, featured) and what each enquiry cost. */
    private function campaignMetrics(Collection $inPeriod): array
    {
        $sources = [
            ['sponsored_adverts', 'created_by', 'views_count', 'inquiries_count'],
            ['promoted_adverts', 'user_id', 'views_count', 'inquiries_count'],
            ['featured_adverts', 'customer_id', 'view_count', 'contact_count'],
        ];

        $live = $views = $enquiries = 0;
        foreach ($sources as [$table, $owner, $viewsColumn, $enquiriesColumn]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $owner)) {
                continue;
            }
            $owned = DB::table($table)->where($owner, $this->customerId);
            $live += (clone $owned)->where('is_active', true)->count();
            $views += (int) (clone $owned)->sum($viewsColumn);
            $enquiries += (int) (clone $owned)->sum($enquiriesColumn);
        }

        $spend = (float) $inPeriod->where('kind', 'ad_spend')->sum('amount');

        return [
            $this->metric('active', 'Live campaigns', $live),
            $this->metric('spend', 'Advert spend', $spend, 'money', 'In this period'),
            $this->metric('views', 'Views', $views, 'count', 'All campaigns'),
            $this->metric('enquiries', 'Enquiries', $enquiries, 'count', 'All campaigns'),
            $this->metric('cost_per_enquiry', 'Cost per enquiry', $enquiries > 0 ? $spend / $enquiries : 0, 'money'),
        ];
    }

    /**
     * Count, gross value and (when tracked) seller earnings and platform fees for sales in the period.
     *
     * @param  \Illuminate\Database\Query\Builder  $sales  paid sales only, not yet limited to the period
     */
    private function salesMetrics($sales, ?CarbonImmutable $from, CarbonImmutable $to, $dateColumn, string $countLabel, string $grossColumn, string $grossLabel = 'Gross sales', ?string $earningsColumn = null, ?string $feeColumn = null): array
    {
        $inPeriod = (clone $sales)
            ->when($from, fn ($q) => $q->where($dateColumn, '>=', $from))
            ->where($dateColumn, '<=', $to);

        $metrics = [
            $this->metric('sales_count', $countLabel, (clone $inPeriod)->count(), 'count', 'In this period'),
            $this->metric('gross_sales', $grossLabel, (clone $inPeriod)->sum($grossColumn), 'money', $earningsColumn ? 'Before platform fee' : null),
        ];
        if ($earningsColumn) {
            $metrics[] = $this->metric('earnings', 'Your earnings', (clone $inPeriod)->sum($earningsColumn), 'money', 'After platform fee');
        }
        if ($feeColumn) {
            $metrics[] = $this->metric('fees', 'Platform fees', (clone $inPeriod)->sum($feeColumn), 'money');
        }

        return $metrics;
    }

    private function jobMetrics(?CarbonImmutable $from, CarbonImmutable $to, Collection $inPeriod): array
    {
        if (! Schema::hasTable('jobs')) {
            return [];
        }

        $jobs = fn () => DB::table('jobs')->where('user_id', $this->customerId);
        $spend = (float) $inPeriod->whereIn('kind', ['ad_spend', 'expense'])->sum('amount');
        $metrics = [
            $this->metric('open_roles', 'Open roles', $jobs()->where('is_active', true)->count()),
            $this->metric('hiring_spend', 'Hiring spend', $spend, 'money', 'Job adverts & recruitment costs'),
        ];

        if (Schema::hasTable('job_applications')) {
            $apps = fn () => DB::table('job_applications as a')
                ->join('jobs as j', 'j.id', '=', 'a.job_id')
                ->where('j.user_id', $this->customerId);
            $applications = $apps()
                ->when($from, fn ($q) => $q->where('a.created_at', '>=', $from))
                ->where('a.created_at', '<=', $to)
                ->count();
            $hires = $apps()->where('a.status', 'hired')->count();

            array_push(
                $metrics,
                $this->metric('applications', 'Applications', $applications, 'count', 'In this period'),
                $this->metric('cost_per_application', 'Cost per application', $applications > 0 ? $spend / $applications : 0, 'money'),
                $this->metric('hired', 'Hires', $hires)
            );
        }

        return $metrics;
    }

    private function genericMetrics(Collection $inPeriod): array
    {
        $income = $inPeriod->where('kind', 'income');

        return [
            $this->metric('sales', 'Sales & payments received', $income->count(), 'count', 'In this period'),
            $this->metric('income', 'Money in', $income->sum('amount'), 'money'),
            $this->metric('ad_payments', 'Advert payments', $inPeriod->where('kind', 'ad_spend')->count()),
        ];
    }

    private function personalMetrics(Collection $inPeriod): array
    {
        return [
            $this->metric('purchases', 'Purchases on WWA', $inPeriod->where('kind', 'purchase')->count(), 'count', 'In this period'),
            $this->metric('purchase_total', 'Spent on purchases', $inPeriod->where('kind', 'purchase')->sum('amount'), 'money'),
            $this->metric('ad_total', 'Spent on adverts', $inPeriod->where('kind', 'ad_spend')->sum('amount'), 'money'),
        ];
    }

    // ------------------------------------------------------------------
    // Stock (property / vehicle) list for sale & resale tracking
    // ------------------------------------------------------------------

    /** Live listings owned by this customer (soft-deleted rows excluded where supported). */
    private function ownedListings(string $table)
    {
        $q = DB::table($table)->where('user_id', $this->customerId);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $q->whereNull('deleted_at');
        }

        return $q;
    }

    public function hasStockColumns(string $table): bool
    {
        return Schema::hasTable($table)
            && Schema::hasColumn($table, 'sale_status')
            && Schema::hasColumn($table, 'purchase_price');
    }

    private function stockListings(string $category): ?array
    {
        $table = self::STOCK_TABLES[$category] ?? null;
        if (! $table || ! $this->hasStockColumns($table)) {
            return null;
        }

        $typeColumn = $category === 'property' ? 'category' : 'advert_type';

        try {
            return $this->ownedListings($table)
                ->orderByRaw("FIELD(sale_status, 'under_offer', 'available', 'let', 'sold')")
                ->orderByDesc('updated_at')
                ->limit(100)
                ->get([
                    'id', 'title', 'price', 'currency', DB::raw("{$typeColumn} as listing_kind"), 'sale_status',
                    'sold_price', 'sold_at', 'acquired_for_resale', 'purchase_price', 'purchased_at',
                ])
                ->map(fn ($l) => [
                    'id' => (int) $l->id,
                    'listing_type' => $category,
                    'title' => $l->title,
                    'kind' => $l->listing_kind,
                    'price' => $l->price !== null ? (float) $l->price : null,
                    'currency' => $l->currency,
                    'sale_status' => $l->sale_status ?: 'available',
                    'sold_price' => $l->sold_price !== null ? (float) $l->sold_price : null,
                    'sold_at' => $l->sold_at,
                    'acquired_for_resale' => (bool) $l->acquired_for_resale,
                    'purchase_price' => $l->purchase_price !== null ? (float) $l->purchase_price : null,
                    'purchased_at' => $l->purchased_at,
                    'profit' => ($l->sale_status === 'sold' && $l->acquired_for_resale && $l->sold_price !== null && $l->purchase_price !== null)
                        ? round((float) $l->sold_price - (float) $l->purchase_price, 2)
                        : null,
                ])
                ->all();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Suggested expense groups shown in the add-entry form. */
    public function expenseGroups(string $category): array
    {
        $common = ['Staff & wages', 'Rent & utilities', 'Insurance', 'Software & subscriptions', 'Travel', 'Professional fees'];

        $specific = match ($category) {
            'property' => ['Repairs & refurbishment', 'Legal & conveyancing', 'Stamp duty & taxes', 'Agent fees', 'Mortgage interest', 'Service charges'],
            'vehicles' => ['Repairs & servicing', 'MOT & road tax', 'Fuel', 'Valeting & preparation', 'Auction fees', 'Vehicle insurance'],
            'jobs' => ['Recruitment tools', 'Background checks', 'Interview costs'],
            'services' => ['Materials', 'Equipment', 'Subcontractors'],
            'books' => ['Printing', 'Editing & design', 'Distribution'],
            'buy-sell', 'classifieds', 'stores' => ['Stock & materials', 'Packaging', 'Postage & delivery'],
            'events' => ['Venue hire', 'Catering', 'Equipment hire', 'Performers'],
            'resorts' => ['Housekeeping', 'Maintenance', 'Booking platform fees'],
            default => [],
        };

        return array_values(array_unique(array_merge($specific, $common)));
    }
}
