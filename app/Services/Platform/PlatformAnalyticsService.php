<?php

namespace App\Services\Platform;

use App\Models\PlatformActivityEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Platform-wide reporting from authoritative records. Every metric declares
 * its source tables; when no source exists the metric is returned as
 * `supported: false` with a reason instead of a fabricated number.
 */
class PlatformAnalyticsService
{
    public const FILTER_CATEGORIES = ['accounts', 'traffic', 'adverts', 'content', 'jobs', 'marketplace', 'payments', 'admin', 'other'];

    private array $columns = [];
    private array $aggregates = [];

    public function resolveRange(string $key = '30d', ?string $from = null, ?string $to = null): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $today = Carbon::now($timezone)->startOfDay();
        $key = in_array($key, ['today', '7d', '30d', 'custom'], true) ? $key : '30d';

        if ($key === 'custom') {
            if (! $from || ! $to) {
                throw ValidationException::withMessages(['range' => 'Custom range requires both from and to dates.']);
            }

            $start = Carbon::createFromFormat('Y-m-d', $from, $timezone)->startOfDay();
            $end = Carbon::createFromFormat('Y-m-d', $to, $timezone)->endOfDay();

            if ($end->lt($start)) {
                throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
            }

            $days = (int) $start->diffInDays($end) + 1;
            $max = 366;
            if ($days > $max) {
                throw ValidationException::withMessages(['range' => "Date range may not exceed {$max} days."]);
            }

            return ['key' => 'custom', 'from' => $start, 'to' => $end, 'days' => $days];
        }

        $days = match ($key) {
            'today' => 1,
            '7d' => 7,
            default => 30,
        };

        return [
            'key' => $key,
            'from' => $today->copy()->subDays($days - 1),
            'to' => $today->copy()->endOfDay(),
            'days' => $days,
        ];
    }

    public function summary(array $range, ?string $category = null, string $platform = 'all'): array
    {
        $this->prepareAggregates($range, $platform);
        $metrics = [];
        foreach ($this->definitions() as $definition) {
            if ($category && $definition['category'] !== $category) {
                continue;
            }
            $metrics[] = $this->computeMetric($definition, $range, $platform);
        }

        return [
            'range' => [
                'key' => $range['key'],
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
                'days' => $range['days'],
            ],
            'generated_at' => Carbon::now()->toIso8601String(),
            'platform' => $platform,
            'filter_categories' => self::FILTER_CATEGORIES,
            'lifetime_counters' => $this->lifetimeCounters(),
            'categories' => $platform === 'all' ? $this->postCategories($range) : [],
            'metrics' => $metrics,
            'recent_activity' => $this->activity($range, null, $platform, null, 10)['items'],
        ];
    }

    public function activity(array $range, ?string $category, string $platform, ?string $eventType, int $perPage = 20): array
    {
        $query = PlatformActivityEvent::query()
            ->between($range['from'], $range['to'])
            ->when($category, fn ($q) => $q->where('category', $category))
            ->when($platform !== 'all', fn ($q) => $q->where('platform', $platform))
            ->when($eventType, fn ($q) => $q->where('event_type', $eventType))
            ->latest('created_at');

        $paginated = $query->paginate(max(5, min(100, $perPage)));

        return [
            'items' => collect($paginated->items())->map(fn (PlatformActivityEvent $event) => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'category' => $event->category,
                'platform' => $event->platform,
                'origin' => $event->source,
                'actor_type' => $event->actor_type,
                'actor_id' => $event->actor_id,
                'actor_email' => $this->maskEmail($event->actor_email),
                'country' => $event->country,
                'city' => $event->city,
                'device_type' => $event->device_type,
                'browser' => $event->browser,
                'http_status' => $event->http_status,
                'error_code' => \App\Support\ActivityPrivacy::error($event->http_status)[0],
                'error_summary' => \App\Support\ActivityPrivacy::error($event->http_status)[1],
                'correlation_id' => $event->correlation_id,
                'created_at' => optional($event->created_at)->toIso8601String(),
            ])->values()->all(),
            'pagination' => [
                'page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ];
    }

    private function definitions(): array
    {
        return [
            ['key' => 'registrations', 'label' => 'Registrations', 'category' => 'accounts', 'sources' => [['table' => 'customer']]],
            ['key' => 'active_users', 'label' => 'Active users', 'category' => 'accounts', 'type' => 'activity', 'distinct' => 'actor_id'],
            ['key' => 'pageviews', 'label' => 'Pageviews', 'category' => 'traffic', 'sources' => [['table' => 'traffic_events']]],
            ['key' => 'sessions', 'label' => 'Sessions', 'category' => 'traffic', 'sources' => [['table' => 'traffic_events', 'distinct' => 'session_id']]],
            ['key' => 'advert_views', 'label' => 'Advert views', 'category' => 'adverts', 'sources' => [['table' => 'listing_analytics', 'where' => ['event_type' => 'view']]]],
            ['key' => 'advert_clicks', 'label' => 'Advert clicks', 'category' => 'adverts', 'sources' => [['table' => 'listing_analytics', 'where' => ['event_type' => 'click']]]],
            ['key' => 'advert_impressions', 'label' => 'Advert impressions (deduplicated)', 'category' => 'adverts', 'sources' => [['table' => 'listing_analytics', 'where' => ['event_type' => 'impression']]]],
            ['key' => 'other_advert_range', 'label' => 'Banner/vehicle/book/sponsored/promoted (date range)', 'category' => 'adverts',
                'reason' => 'Only lifetime counters exist for these adverts; no timestamped event source. See lifetime_counters.'],
            ['key' => 'advert_shares', 'label' => 'Advert shares', 'category' => 'adverts', 'sources' => [['table' => 'advert_shares']]],
            ['key' => 'posts', 'label' => 'Posts created', 'category' => 'content', 'sources' => $this->postSources()],
            ['key' => 'searches', 'label' => 'Searches', 'category' => 'content', 'type' => 'activity', 'event_types' => ['search']],
            ['key' => 'job_applications', 'label' => 'Job applications', 'category' => 'jobs', 'sources' => [['table' => 'job_applications']]],
            ['key' => 'enquiries', 'label' => 'Enquiries', 'category' => 'marketplace', 'sources' => [['table' => 'property_enquiries'], ['table' => 'vehicle_enquiries'], ['table' => 'buy_sell_enquiries']]],
            ['key' => 'bookings', 'label' => 'Bookings', 'category' => 'marketplace', 'sources' => [['table' => 'travel_bookings'], ['table' => 'venue_bookings']]],
            ['key' => 'purchases', 'label' => 'Purchases / orders', 'category' => 'payments', 'sources' => $this->purchaseSources()],
            ['key' => 'payments', 'label' => 'Successful payment records', 'category' => 'payments', 'sources' => $this->paymentSources('successful')],
            ['key' => 'payments_pending', 'label' => 'Pending payment records', 'category' => 'payments', 'sources' => $this->paymentSources('pending')],
            ['key' => 'payments_failed', 'label' => 'Failed payment records', 'category' => 'payments', 'sources' => $this->paymentSources('failed')],
            ['key' => 'payments_refunded', 'label' => 'Refunded payment records', 'category' => 'payments', 'sources' => $this->paymentSources('refunded')],
            ['key' => 'payments_unclassified', 'label' => 'Unclassified payment records', 'category' => 'payments', 'sources' => $this->paymentSources('unclassified')],
        ];
    }

    private function paymentSources(string $bucket): array
    {
        $standard = [
            'successful' => ['completed'], 'pending' => ['pending'],
            'failed' => ['failed', 'cancelled', 'expired'], 'refunded' => ['refunded'],
        ];
        $crypto = [
            'successful' => ['finished', 'confirmed', 'completed', 'paid', 'success'],
            'pending' => ['waiting', 'confirming', 'sending', 'partially_paid'],
            'failed' => ['failed', 'expired', 'cancelled'], 'refunded' => ['refunded'],
        ];

        if ($bucket === 'unclassified') {
            // Everything outside the audited vocabulary is labelled, never
            // silently counted as successful. Mock crypto rows are excluded.
            return [
                ['table' => 'verified_payment_references', 'where_not_in' => ['status' => array_merge(...array_values($standard))]],
                ['table' => 'book_payments', 'where_not_in' => ['status' => array_merge(...array_values($standard))]],
                ['table' => 'crypto_payments', 'where' => ['mock' => false],
                    'where_not_in' => ['status' => array_merge(...array_values($crypto))]],
            ];
        }

        return [
            ['table' => 'verified_payment_references', 'where_in' => ['status' => $standard[$bucket]]],
            ['table' => 'book_payments', 'where_in' => ['status' => $standard[$bucket]]],
            ['table' => 'crypto_payments', 'where_in' => ['status' => $crypto[$bucket]], 'where' => ['mock' => false]],
        ];
    }

    private function postSources(): array
    {
        return [
            ['table' => 'jobs', 'category' => 'jobs'],
            ['table' => 'properties', 'category' => 'property'],
            ['table' => 'vehicles_adverts', 'category' => 'vehicles'],
            ['table' => 'books', 'category' => 'books'],
            ['table' => 'services', 'category' => 'services'],
            ['table' => 'events', 'category' => 'events'],
            ['table' => 'venues', 'category' => 'events'],
            ['table' => 'funding_projects', 'category' => 'funding'],
            ['table' => 'donations', 'category' => 'donations'],
            ['table' => 'buy_sell_adverts', 'category' => 'classifieds'],
        ];
    }

    private function purchaseSources(): array
    {
        return [
            ['table' => 'store_orders'],
            ['table' => 'service_orders'],
            ['table' => 'book_purchases'],
            ['table' => 'buy_sell_purchases'],
            ['table' => 'template_purchases'],
            ['table' => 'business_tool_purchases'],
            ['table' => 'image_advert_purchases'],
            ['table' => 'banner_purchases'],
            ['table' => 'book_advert_purchases'],
        ];
    }

    private function computeMetric(array $definition, array $range, string $platform): array
    {
        if (in_array($definition['key'], ['pageviews', 'sessions'], true)) {
            $traffic = \App\Models\TrafficEvent::query()->between($range['from'], $range['to'])
                ->when($platform !== 'all', fn ($query) => $query->where('platform', $platform));
            $distinct = $definition['key'] === 'sessions';
            $rows = (clone $traffic)->selectRaw('DATE(created_at) as day, COUNT('.($distinct ? 'DISTINCT session_id' : '*').') as total')
                ->groupBy('day')->pluck('total', 'day')->all();
            $result = $this->result($definition, $this->fillSeries($rows, $range), ['traffic_events']);
            $result['value'] = $distinct ? (clone $traffic)->distinct()->count('session_id') : (clone $traffic)->count();
            return $result;
        }

        if (! empty($definition['reason'])) {
            return $this->result($definition, $this->fillSeries([], $range), [], $definition['reason']);
        }

        if (($definition['type'] ?? null) === 'activity') {
            $query = PlatformActivityEvent::query()->between($range['from'], $range['to']);
            $query->where('event_type', '!=', 'admin_access')
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'admin'));
            if (! empty($definition['event_types'])) {
                $query->whereIn('event_type', $definition['event_types']);
            }
            if ($platform !== 'all') {
                $query->where('platform', $platform);
            }
            $column = $definition['distinct'] ?? null;
            if ($definition['key'] === 'searches') {
                $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.search_kind')) = ?", ['submitted']);
            }
            if ($column) {
                $query->where('actor_type', 'customer')->whereNotNull('actor_id');
            }
            $total = $column
                ? DB::query()->fromSub((clone $query)->select('actor_type', 'actor_id')->distinct(), 'actors')->count()
                : (clone $query)->count();
            $rows = $query
                ->selectRaw($column
                    ? "DATE(created_at) as day, COUNT(DISTINCT {$column}) as total"
                    : 'DATE(created_at) as day, COUNT(*) as total')
                ->groupBy('day')
                ->pluck('total', 'day')
                ->all();

            $result = $this->result($definition, $this->fillSeries($rows, $range), ['platform_activity_events']);
            $result['value'] = $total;

            return $result;
        }

        if ($platform !== 'all' && ! in_array($definition['key'], ['pageviews', 'sessions'], true)) {
            return $this->result($definition, $this->fillSeries([], $range), [], 'Source records do not carry reliable platform attribution.');
        }

        $series = [];
        $used = [];
        $missing = [];

        foreach ($definition['sources'] as $source) {
            $table = $source['table'];
            $date = $source['date'] ?? 'created_at';

            if (! $this->sourceAvailable($source)) {
                $missing[] = $table;
                continue;
            }

            $used[] = $table;
            $rows = $this->aggregates[$this->sourceKey($source)] ?? [];

            foreach ($rows as $day => $total) {
                $series[$day] = ($series[$day] ?? 0) + (int) $total;
            }
        }

        $reason = $used ? null : 'No authoritative source table found.';

        return $this->result($definition, $this->fillSeries($series, $range), $used, $reason, $missing);
    }

    /**
     * Authoritative advert counters. Each category is read from exactly one
     * table/column, so the same event is never summed twice; these are lifetime
     * totals and are deliberately not mixed into date-range metrics.
     */
    public function lifetimeCounters(): array
    {
        $sources = [
            ['key' => 'banner', 'label' => 'Banner', 'table' => 'banner_ads', 'views' => 'views_count', 'clicks' => 'clicks_count',
                'caveat' => 'Two routes increment this counter (detail show and track-view/click); totals may include duplicate calls.'],
            ['key' => 'vehicle', 'label' => 'Vehicle', 'table' => 'vehicles', 'views' => 'views', 'clicks' => 'clicks',
                'caveat' => 'Vehicle view/click counters are also incremented by more than one route.'],
            ['key' => 'book', 'label' => 'Book', 'table' => 'books', 'views' => 'views_count', 'clicks' => null],
            ['key' => 'sponsored', 'label' => 'Sponsored', 'table' => 'sponsored_adverts', 'views' => 'views_count', 'clicks' => 'clicks_count'],
            ['key' => 'promoted', 'label' => 'Promoted', 'table' => 'promoted_adverts', 'views' => 'views_count', 'clicks' => 'clicks_count'],
        ];

        $out = [];
        foreach ($sources as $source) {
            foreach (['views', 'clicks'] as $kind) {
                $column = $source[$kind];
                if ($column === null) {
                    continue;
                }
                $supported = Schema::hasTable($source['table']) && Schema::hasColumn($source['table'], $column);
                $out[] = [
                    'key' => $source['key'].'_'.$kind,
                    'label' => $source['label'].' '.ucfirst($kind).' (lifetime)',
                    'value' => $supported ? (int) DB::table($source['table'])->sum($column) : null,
                    'supported' => $supported,
                    'reason' => $supported ? null : "{$source['table']}.{$column} is not available.",
                    'source' => $source['table'].'.'.$column,
                    'range_applicable' => false,
                    'caveat' => $source['caveat'] ?? 'Lifetime counter; no event timestamps.',
                ];
            }
        }

        return $out;
    }

    private function postCategories(array $range): array
    {
        $out = [];

        foreach ($this->postSources() as $source) {
            $table = $source['table'];
            if (! $this->sourceAvailable($source)) {
                continue;
            }

            $rows = $this->aggregates[$this->sourceKey($source)] ?? [];

            $daily = $this->fillSeries($rows, $range);
            $out[] = [
                'category' => $source['category'],
                'table' => $table,
                'value' => array_sum(array_column($daily, 'value')),
                'daily' => $daily,
            ];
        }

        usort($out, fn ($a, $b) => $b['value'] <=> $a['value']);

        return $out;
    }

    private function result(array $definition, array $daily, array $used, ?string $reason = null, array $missing = []): array
    {
        return [
            'key' => $definition['key'],
            'label' => $definition['label'],
            'category' => $definition['category'],
            'value' => array_sum(array_column($daily, 'value')),
            'supported' => $reason === null,
            'reason' => $reason,
            'sources' => $used,
            'missing_sources' => $missing,
            'daily' => $daily,
        ];
    }

    private function sourceKey(array $source): string
    {
        unset($source['category']);

        return md5(json_encode($source));
    }

    private function sourceAvailable(array $source): bool
    {
        $required = array_merge([$source['date'] ?? 'created_at'],
            array_keys($source['where'] ?? []), array_keys($source['where_in'] ?? []),
            array_keys($source['where_not_in'] ?? []),
            isset($source['distinct']) ? [$source['distinct']] : []);

        return isset($this->columns[$source['table']])
            && ! array_diff($required, $this->columns[$source['table']]);
    }

    /** Batch daily aggregates in one round-trip and reuse post series. */
    private function prepareAggregates(array $range, string $platform): void
    {
        $sources = [];
        foreach ($this->definitions() as $definition) {
            foreach ($definition['sources'] ?? [] as $source) {
                $sources[$this->sourceKey($source)] = $source;
            }
        }
        $tables = array_unique(array_column($sources, 'table'));
        $this->columns = [];
        $this->aggregates = [];
        // The application uses MySQL; metadata is read once, not twice per metric.
        foreach (DB::table('information_schema.columns')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->whereIn('table_name', $tables)->get(['table_name', 'column_name']) as $column) {
            $this->columns[$column->table_name][] = $column->column_name;
        }

        $union = null;
        foreach ($sources as $key => $source) {
            if (! $this->sourceAvailable($source)) {
                continue;
            }
            if ($platform !== 'all' && $source['table'] !== 'traffic_events') {
                continue;
            }
            $date = $source['date'] ?? 'created_at';
            $distinct = $source['distinct'] ?? null;
            $query = DB::table($source['table'])->whereBetween($date, [$range['from'], $range['to']]);
            foreach ($source['where'] ?? [] as $column => $value) {
                $query->where($column, $value);
            }
            foreach ($source['where_in'] ?? [] as $column => $values) {
                $query->whereIn($column, $values);
            }
            foreach ($source['where_not_in'] ?? [] as $column => $values) {
                $query->whereNotIn($column, $values);
            }
            if ($platform !== 'all') {
                $query->where('platform', $platform);
            }
            $query->selectRaw("? as source_key, DATE({$date}) as day, COUNT(".($distinct ? "DISTINCT {$distinct}" : '*').') as total', [$key])->groupBy('day');
            $union = $union ? $union->unionAll($query) : $query;
        }
        if ($union) {
            foreach ($union->get() as $row) {
                $this->aggregates[$row->source_key][$row->day] = (int) $row->total;
            }
        }
    }

    private function fillSeries(array $rows, array $range): array
    {
        $out = [];
        $cursor = $range['from']->copy()->startOfDay();
        $end = $range['to']->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $day = $cursor->toDateString();
            $out[] = ['date' => $day, 'value' => (int) ($rows[$day] ?? 0)];
            $cursor->addDay();
        }

        return $out;
    }

    private function maskEmail(?string $email): ?string
    {
        if (! $email || ! str_contains($email, '@')) {
            return $email;
        }

        [$name, $domain] = explode('@', $email, 2);

        return mb_substr($name, 0, 1).'***@'.$domain;
    }
}
