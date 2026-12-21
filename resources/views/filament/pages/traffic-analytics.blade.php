<x-filament-panels::page>
    <style>html:not(.dark) .analytics-page, html:not(.dark) .analytics-page h2, html:not(.dark) .analytics-page h3, html:not(.dark) .analytics-page .text-xl, html:not(.dark) .analytics-page .text-lg { color: #111827 !important; } html:not(.dark) .analytics-page .text-gray-500 { color: #6b7280 !important; }</style>
    <div class="analytics-page space-y-5 text-gray-900 dark:text-gray-100">
        <p class="text-sm text-gray-500 dark:text-gray-400">Recorded page events only. QA benchmark traffic may be included in this environment; these are not production audience figures.</p>
        @if ($error)<div role="alert" class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-950/30 dark:text-danger-300">{{ $error }}</div>@endif
        <div class="flex flex-wrap items-end gap-3">
            <label class="text-sm">Range <select wire:model="range" class="fi-select mt-1 block rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800"><option value="today">Today</option><option value="7d">7 days</option><option value="30d">30 days</option></select></label>
            <x-filament::button wire:click="refresh" wire:loading.attr="disabled" wire:target="refresh">Refresh</x-filament::button>
            <span class="text-xs text-gray-500">{{ $summary['range']['from'] ?? '' }} – {{ $summary['range']['to'] ?? '' }}</span>
        </div>
        <section aria-label="Traffic totals" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach (['pageviews' => 'Pageviews', 'visits' => 'Visits', 'unique_visitors' => 'Unique visitors', 'pages_per_visit' => 'Pages / visit'] as $key => $label)
                <div class="rounded-xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-700 dark:bg-gray-900"><div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div><div class="mt-1 text-xl font-semibold tabular-nums">{{ $key === 'pages_per_visit' ? number_format((float) ($summary['totals'][$key] ?? 0), 2) : number_format((int) ($summary['totals'][$key] ?? 0)) }}</div></div>
            @endforeach
        </section>
        <p class="text-xs text-gray-500 dark:text-gray-400">A visit is one distinct traffic session ID with a recorded page event; platform sessions use the same traffic source. Login/activity events are not visits.</p>
        @php
            $trend = $summary['trend'] ?? [];
            $maximum = max(1, ...array_column($trend, 'pageviews'));
        @endphp
        <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <h2 class="font-semibold">Pageviews by day</h2>
            <div class="mt-4 flex h-36 items-end gap-1" role="img" aria-label="Daily pageviews from recorded traffic events">
                @foreach ($trend as $day)
                    <div class="group relative min-w-0 flex-1 rounded-t bg-primary-500 dark:bg-primary-400" style="height: {{ max(2, round(100 * $day['pageviews'] / $maximum)) }}%" title="{{ $day['date'] }}: {{ $day['pageviews'] }} pageviews, {{ $day['sessions'] }} visits"><span class="sr-only">{{ $day['date'] }}: {{ $day['pageviews'] }} pageviews</span></div>
                @endforeach
            </div>
            <div class="mt-2 flex justify-between text-xs text-gray-500"><span>{{ $trend[0]['date'] ?? 'No data' }}</span><span>{{ count($trend) ? $trend[count($trend)-1]['date'] : '' }}</span></div>
        </section>
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach (['top_pages' => ['Top pages', 'path'], 'categories' => ['Categories', 'category'], 'referrers' => ['Referrals', 'referrer'], 'devices' => ['Devices', 'device'], 'browsers' => ['Browsers', 'browser']] as $key => [$title, $field])
                <section class="min-w-0 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <h2 class="font-semibold">{{ $title }}</h2>
                    <div class="mt-2 divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($summary[$key] ?? [] as $row)
                            <div class="flex min-w-0 items-center justify-between gap-3 py-2 text-sm"><span class="min-w-0 break-all">{{ $row[$field] ?? 'unknown' }}</span><span class="shrink-0 tabular-nums text-gray-500 dark:text-gray-400">{{ number_format($row['pageviews']) }}</span></div>
                        @empty <p class="py-2 text-sm text-gray-500">No recorded data in this range.</p>@endforelse
                    </div>
                </section>
            @endforeach
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"><h2 class="font-semibold">Geography</h2><p class="mt-2 text-sm text-gray-500 dark:text-gray-400">N/A — traffic events do not record a reliable country or city. Activity-event geography is a different dataset.</p></section>
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"><h2 class="font-semibold">Website / app</h2><p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Platform-specific pageviews are available from the Platform Analytics filter. Traffic totals here combine recorded website and app page events.</p></section>
        </div>
    </div>
</x-filament-panels::page>
