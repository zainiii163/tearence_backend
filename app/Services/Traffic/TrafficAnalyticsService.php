<?php

namespace App\Services\Traffic;

use App\Models\TrafficEvent;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Database-backed aggregation for the Super Admin traffic dashboard.
 *
 * All metrics are derived from traffic_events; nothing is simulated. When a
 * day has no events the trend is filled with zeroes so charts stay continuous.
 */
class TrafficAnalyticsService
{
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
            $max = (int) config('traffic.max_range_days', 366);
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

    public function summary(array $range): array
    {
        $base = TrafficEvent::query()->between($range['from'], $range['to']);

        $pageviews = (int) (clone $base)->count();
        $sessions = (int) (clone $base)->distinct()->count('session_id');
        $visitors = (int) (clone $base)->distinct()->count('visitor_hash');

        return [
            'range' => [
                'key' => $range['key'],
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
                'days' => $range['days'],
            ],
            'totals' => [
                'pageviews' => $pageviews,
                // A visit is one session; both keys are exposed for consumers.
                'visits' => $sessions,
                'sessions' => $sessions,
                'unique_visitors' => $visitors,
                'pages_per_visit' => $sessions > 0 ? round($pageviews / $sessions, 2) : 0,
            ],
            'trend' => $this->trend($base, $range),
            'top_pages' => $this->breakdown($base, 'path', 'path'),
            'categories' => $this->breakdown($base, 'category', 'category'),
            'referrers' => $this->referrers($base),
            'devices' => $this->breakdown($base, 'device_type', 'device'),
            'browsers' => $this->breakdown($base, 'browser', 'browser'),
        ];
    }

    public function pages(array $range, int $limit = 50): array
    {
        $limit = max(10, min(100, $limit));

        return $this->breakdown(TrafficEvent::query()->between($range['from'], $range['to']), 'path', 'path', $limit);
    }

    private function trend($query, array $range): array
    {
        $rows = (clone $query)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as pageviews, COUNT(DISTINCT session_id) as sessions, COUNT(DISTINCT visitor_hash) as visitors')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->keyBy('day');

        $trend = [];
        $cursor = $range['from']->copy()->startOfDay();
        $end = $range['to']->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $day = $cursor->toDateString();
            $row = $rows->get($day);
            $trend[] = [
                'date' => $day,
                'pageviews' => (int) ($row->pageviews ?? 0),
                'sessions' => (int) ($row->sessions ?? 0),
                'visitors' => (int) ($row->visitors ?? 0),
            ];
            $cursor->addDay();
        }

        return $trend;
    }

    private function breakdown($query, string $column, string $alias, int $limit = 20): array
    {
        return (clone $query)
            ->selectRaw("{$column} as {$alias}, COUNT(*) as pageviews, COUNT(DISTINCT visitor_hash) as visitors")
            ->groupBy($column)
            ->orderByDesc('pageviews')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                $alias => $row->{$alias} ?: 'unknown',
                'pageviews' => (int) $row->pageviews,
                'visitors' => (int) $row->visitors,
            ])
            ->values()
            ->all();
    }

    private function referrers($query): array
    {
        return (clone $query)
            ->selectRaw("COALESCE(referrer_host, 'direct') as referrer, COUNT(*) as pageviews, COUNT(DISTINCT visitor_hash) as visitors")
            ->groupByRaw("COALESCE(referrer_host, 'direct')")
            ->orderByDesc('pageviews')
            ->limit(20)
            ->get()
            ->map(fn ($row) => [
                'referrer' => $row->referrer ?: 'direct',
                'pageviews' => (int) $row->pageviews,
                'visitors' => (int) $row->visitors,
            ])
            ->values()
            ->all();
    }
}
