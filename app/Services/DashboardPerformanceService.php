<?php

namespace App\Services;

use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Live numbers for the dashboard "Performance snapshot" (Clive, Oct 2026).
 *
 * Every ring is computed from the customer's own adverts and orders; nothing is made up.
 * Weekly views come from dashboard_daily_stats: one snapshot of running totals per day.
 */
class DashboardPerformanceService
{
    private const PAID = ['paid', 'completed', 'complete', 'succeeded', 'success', 'captured'];

    private Customer $customer;

    public function __construct(private UserAdvertInventoryService $inventory) {}

    public function forCustomer(Customer $customer): self
    {
        $clone = clone $this;
        $clone->customer = $customer;
        $clone->inventory = $this->inventory->forCustomer($customer);

        return $clone;
    }

    public function build(): array
    {
        $rows = $this->inventory->all();
        $summary = $this->inventory->summary($rows);
        $this->snapshot($summary);

        $sales = $this->sales();
        $purchases = $this->purchases();
        $alerts = $this->alerts();

        $total = $summary['total'];
        $interactions = $summary['saves'] + $summary['enquiries'] + $summary['clicks'];
        $forSale = $rows->where('state', 'active')->count();
        $soldCount = $sales['count'];

        return [
            'adverts' => $this->advertAnalytics($rows, $summary, $sales),
            'rings' => [
                'active_ads' => [
                    'label' => 'Active ads',
                    'percent' => $this->pct($summary['active'], $total),
                    'display' => $total ? null : '0',
                    'detail' => [
                        'counts' => [
                            'total' => $total,
                            'active' => $summary['active'],
                            'pending' => $summary['pending'],
                            'paused' => $summary['paused'],
                            'expired' => $summary['expired'],
                            'expiring_soon' => $summary['expiring_soon'],
                            'sold' => $rows->where('state', 'sold')->count(),
                        ],
                        'items' => $this->topRows($rows->where('state', 'active'), fn ($r) => $r['stats']['views'] ?? 0),
                    ],
                ],
                'engagement' => [
                    'label' => 'Engagement',
                    // Share of views that turned into a save, enquiry/application or click
                    'percent' => $this->pct($interactions, $summary['views']),
                    'display' => $summary['views'] ? null : '0',
                    'detail' => [
                        'counts' => [
                            'views' => $summary['views'],
                            'saves' => $summary['saves'],
                            'enquiries' => $summary['enquiries'],
                            'clicks' => $summary['clicks'],
                        ],
                        'items' => $this->topRows(
                            $rows,
                            fn ($r) => ($r['stats']['saves'] ?? 0) + ($r['stats']['enquiries'] ?? 0)
                                + ($r['stats']['applications'] ?? 0) + ($r['stats']['clicks'] ?? 0)
                        ),
                    ],
                ],
                'sales' => [
                    'label' => 'Sales',
                    // Sell-through: sold out of everything sold or still for sale
                    'percent' => $this->pct($soldCount, $soldCount + $forSale),
                    'display' => $sales['display'],
                    'detail' => $sales,
                ],
                'purchases' => [
                    'label' => 'Purchases',
                    // Checkouts completed out of all orders started
                    'percent' => $this->pct($purchases['count'], $purchases['started']),
                    'display' => (string) $purchases['count'],
                    'detail' => $purchases,
                ],
                'alerts' => [
                    // A new account has no alerts at all: say so instead of a full "100% clear" ring.
                    'label' => $alerts['total'] ? 'Alerts clear' : 'No alerts yet',
                    'percent' => $alerts['total'] ? $this->pct($alerts['total'] - $alerts['unread'], $alerts['total']) : 0,
                    'display' => $alerts['total'] ? null : '0',
                    'detail' => $alerts,
                ],
            ],
            'weekly_views' => $this->weeklyViews(),
            'totals' => $summary,
        ];
    }

    /** Save today's running totals (one row per day, updated through the day). */
    public function snapshot(?array $summary = null): void
    {
        if (! Schema::hasTable('dashboard_daily_stats')) {
            return;
        }
        $summary ??= $this->inventory->summary($this->inventory->all());
        $now = now();
        DB::table('dashboard_daily_stats')->upsert([[
            'customer_id' => $this->customer->customer_id,
            'date' => $now->toDateString(),
            'views' => $summary['views'],
            'saves' => $summary['saves'],
            'enquiries' => $summary['enquiries'],
            'clicks' => $summary['clicks'],
            'active_adverts' => $summary['active'],
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['customer_id', 'date'], ['views', 'saves', 'enquiries', 'clicks', 'active_adverts', 'updated_at']);
    }

    /**
     * Views gained each of the last 7 days: that day's total minus the previous snapshot.
     * Days before tracking started are null (shown as "not tracked yet").
     */
    public function weeklyViews(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $start = $today->subDays(6);
        $snaps = Schema::hasTable('dashboard_daily_stats')
            ? DB::table('dashboard_daily_stats')
                ->where('customer_id', $this->customer->customer_id)
                ->where('date', '>=', $start->subDays(30)->toDateString())
                ->orderBy('date')
                ->get(['date', 'views', 'saves'])
                ->keyBy(fn ($r) => substr((string) $r->date, 0, 10))
            : collect();

        $days = [];
        for ($d = $start; $d->lte($today); $d = $d->addDay()) {
            $key = $d->toDateString();
            $views = $saves = null;
            if ($snaps->has($key)) {
                $prev = $snaps->filter(fn ($r, $k) => $k < $key)->last();
                if ($prev) {
                    $views = max(0, (int) $snaps[$key]->views - (int) $prev->views);
                    $saves = max(0, (int) $snaps[$key]->saves - (int) $prev->saves);
                }
            }
            $days[] = ['date' => $key, 'day' => strtoupper($d->format('D')), 'views' => $views, 'saves' => $saves];
        }

        return [
            'days' => $days,
            'tracking_since' => optional($snaps->keys()->first(), fn ($k) => $k),
        ];
    }

    private function sales(): array
    {
        $items = collect();
        $marked = [];
        if (Schema::hasTable('advert_sales')) {
            DB::table('advert_sales')->where('customer_id', $this->customer->customer_id)
                ->orderByDesc('sold_at')->get()
                ->each(function ($s) use (&$items, &$marked) {
                    $marked["{$s->advert_type}:{$s->advert_id}"] = true;
                    $items->push($this->saleItem($s->advert_type, $s->advert_id, $s->title, $s->price, $s->currency, $s->sold_at));
                });
        }

        // Property and vehicle sales recorded on the listing itself (finances / stock screens)
        foreach (['properties' => 'properties', 'vehicles' => 'vehicles'] as $type => $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'sale_status')) {
                continue;
            }
            $source = UserAdvertInventoryService::sourceFor($type);
            $owner = $source['owner_column'] ?? 'user_id';
            try {
                DB::table($table)->where($owner, $this->customer->customer_id)
                    ->where('sale_status', 'sold')->whereNotNull('sold_price')
                    ->get(['id', 'title', 'sold_price', 'currency', 'sold_at'])
                    ->each(function ($l) use (&$items, $marked, $type) {
                        if (! isset($marked["{$type}:{$l->id}"])) {
                            $items->push($this->saleItem($type, (string) $l->id, $l->title, $l->sold_price, $l->currency ?? null, $l->sold_at));
                        }
                    });
            } catch (Throwable $e) {
                report($e);
            }
        }

        $items = $items->sortByDesc('sold_at')->values();
        $byCurrency = $items->groupBy('currency')->map(fn ($g) => round((float) $g->sum('price'), 2));

        return [
            'count' => $items->count(),
            'totals' => $byCurrency->all(),
            'display' => $this->moneyDisplay($byCurrency),
            'items' => $items->take(20)->all(),
        ];
    }

    /**
     * Top of the dashboard (Clive, Oct 2026): how the customer's adverts are doing,
     * as likes, shares, enquiries and sales, in total and per advert.
     */
    private function advertAnalytics(Collection $rows, array $summary, array $sales): array
    {
        $soldByKey = collect($sales['items'])->keyBy(fn ($s) => "{$s['type']}:{$s['id']}");
        $activity = fn ($r) => ($r['stats']['saves'] ?? 0) + ($r['stats']['shares'] ?? 0)
            + ($r['stats']['enquiries'] ?? 0) + ($r['stats']['applications'] ?? 0);

        $items = $rows->whereIn('state', ['active', 'paused', 'sold', 'expired'])
            ->sortByDesc(fn ($r) => [$activity($r), $r['stats']['views'] ?? 0])
            ->take(8)
            ->map(function ($r) use ($soldByKey) {
                $sale = $soldByKey->get($r['key']);

                return [
                    'key' => $r['key'],
                    'title' => $r['title'],
                    'type_label' => $r['type_label'],
                    'state' => $r['state'],
                    'view_path' => $r['view_path'],
                    'views' => $r['stats']['views'] ?? 0,
                    'likes' => $r['stats']['saves'] ?? 0,
                    'shares' => $r['stats']['shares'] ?? 0,
                    'enquiries' => ($r['stats']['enquiries'] ?? 0) + ($r['stats']['applications'] ?? 0),
                    'sold' => $sale ? ['price' => $sale['price'], 'currency' => $sale['currency']] : null,
                ];
            })
            ->values()
            ->all();

        return [
            'totals' => [
                'adverts' => $summary['total'],
                'live' => $summary['active'],
                'views' => $summary['views'],
                'likes' => $summary['saves'],
                'shares' => $summary['shares'],
                'enquiries' => $summary['enquiries'],
                'sales' => $sales['count'],
                'sales_display' => $sales['display'],
            ],
            'items' => $items,
        ];
    }

    private function saleItem(string $type, string $id, ?string $title, $price, ?string $currency, $soldAt): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'title' => $title ?: ucfirst($type).' #'.$id,
            'price' => round((float) $price, 2),
            'currency' => strtoupper($currency ?: 'GBP'),
            'sold_at' => $soldAt ? (string) $soldAt : null,
        ];
    }

    /** What the customer bought and paid for through WWA checkouts. */
    private function purchases(): array
    {
        $cid = $this->customer->customer_id;
        $sources = [
            ['buy_sell_purchases', 'buyer_id', 'Buy & Sell', 'title', 'price', 'currency', 'payment_status', 'paid_at', null],
            ['store_orders', 'buyer_id', 'Store', 'title', 'amount', 'currency', 'payment_status', 'created_at', null],
            ['service_orders', 'buyer_id', 'Service', null, 'total_price', null, 'payment_status', 'paid_at', ['services', 'service_id', 'title']],
            ['template_purchases', 'customer_id', 'Template', 'title', 'price_paid', null, 'payment_status', 'paid_at', null],
            ['business_tool_purchases', 'customer_id', 'Business tool', null, 'amount', 'currency', 'status', 'paid_at', ['business_tools', 'tool_id', 'title']],
            ['book_purchases', 'customer_id', 'Book', null, 'price_paid', null, 'payment_status', 'created_at', null],
            ['funding_pledges', 'customer_id', 'Funding', null, 'amount', 'currency', 'status', 'completed_at', ['funding_projects', 'funding_project_id', 'title']],
        ];

        $items = collect();
        $started = 0;
        foreach ($sources as [$table, $owner, $label, $titleCol, $amountCol, $currencyCol, $statusCol, $dateCol, $join]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $owner)) {
                continue;
            }
            try {
                $rows = DB::table($table)->where($owner, $cid)->orderByDesc('created_at')->limit(200)->get();
                $started += $rows->count();
                $titles = $join && Schema::hasTable($join[0])
                    ? DB::table($join[0])->whereIn('id', $rows->pluck($join[1])->filter()->unique())->pluck($join[2], 'id')
                    : collect();
                foreach ($rows as $r) {
                    $status = strtolower((string) ($r->{$statusCol} ?? ''));
                    if (! in_array($status, self::PAID, true)) {
                        continue;
                    }
                    $title = $titleCol ? ($r->{$titleCol} ?? null) : null;
                    if (! $title && $join) {
                        $title = $titles[$r->{$join[1]} ?? null] ?? null;
                    }
                    $items->push([
                        'source' => $label,
                        'title' => $title ?: $label.' purchase',
                        'amount' => round((float) ($r->{$amountCol} ?? 0), 2),
                        'currency' => strtoupper(($currencyCol ? ($r->{$currencyCol} ?? null) : null) ?: 'USD'),
                        'date' => (string) ($r->{$dateCol} ?? $r->created_at ?? ''),
                    ]);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        $items = $items->sortByDesc('date')->values();

        return [
            'count' => $items->count(),
            'started' => $started,
            'totals' => $items->groupBy('currency')->map(fn ($g) => round((float) $g->sum('amount'), 2))->all(),
            'items' => $items->take(20)->all(),
        ];
    }

    private function alerts(): array
    {
        if (! Schema::hasTable('customer_notifications')) {
            return ['total' => 0, 'unread' => 0, 'recent' => []];
        }
        $base = DB::table('customer_notifications')->where('customer_id', $this->customer->customer_id);

        return [
            'total' => (clone $base)->count(),
            'unread' => (clone $base)->whereNull('read_at')->count(),
            'recent' => (clone $base)->orderByDesc('created_at')->limit(5)
                ->get(['id', 'title', 'message', 'read_at', 'created_at'])
                ->map(fn ($n) => (array) $n)->all(),
        ];
    }

    private function topRows(Collection $rows, callable $score, int $limit = 5): array
    {
        return $rows->sortByDesc($score)->take($limit)->map(fn ($r) => [
            'key' => $r['key'],
            'type_label' => $r['type_label'],
            'title' => $r['title'],
            'state' => $r['state'],
            'stats' => $r['stats'],
            'view_path' => $r['view_path'],
        ])->values()->all();
    }

    private function pct(int|float $n, int|float $den): int
    {
        return $den > 0 ? (int) round(min(1, $n / $den) * 100) : 0;
    }

    private function moneyDisplay(Collection $byCurrency): string
    {
        if ($byCurrency->isEmpty()) {
            return '0';
        }
        $symbols = ['GBP' => '£', 'USD' => '$', 'EUR' => '€', 'NGN' => '₦'];
        [$cur, $amt] = [$byCurrency->sortDesc()->keys()->first(), $byCurrency->sortDesc()->first()];
        $text = ($symbols[$cur] ?? $cur.' ').($amt >= 1000 ? round($amt / 1000, 1).'k' : rtrim(rtrim(number_format($amt, 2, '.', ''), '0'), '.'));

        return $byCurrency->count() > 1 ? $text.'+' : $text;
    }
}
