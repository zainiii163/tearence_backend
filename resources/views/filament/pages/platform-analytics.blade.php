<x-filament-panels::page>
    <style>html:not(.dark) .analytics-page, html:not(.dark) .analytics-page h2, html:not(.dark) .analytics-page h3, html:not(.dark) .analytics-page .text-xl, html:not(.dark) .analytics-page .text-lg { color: #111827 !important; } html:not(.dark) .analytics-page .text-gray-500 { color: #6b7280 !important; }</style>
    <div class="analytics-page space-y-5 text-gray-900 dark:text-gray-100">
        <p class="text-sm text-gray-500 dark:text-gray-400">Database-backed activity for the selected range. QA benchmark events may be included in this environment.</p>
        @if ($error)<div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-950/30 dark:text-danger-300">{{ $error }}</div>@endif
        <div class="flex flex-wrap items-end gap-3">
            <label class="text-sm">Range
                <select wire:model="range" class="fi-select block mt-1 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800">
                    <option value="today">Today</option><option value="7d">7 days</option><option value="30d">30 days</option>
                </select>
            </label>
            <label class="text-sm">Category
                <select wire:model="category" class="fi-select block mt-1 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800">
                    <option value="">All categories</option>
                    @foreach (($summary['filter_categories'] ?? []) as $item)<option value="{{ $item }}">{{ ucfirst($item) }}</option>@endforeach
                </select>
            </label>
            <label class="text-sm">Platform
                <select wire:model="platform" class="fi-select block mt-1 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800">
                    <option value="all">All platforms</option><option value="website">Website</option><option value="app">App</option>
                </select>
            </label>
            <x-filament::button wire:click="refresh" wire:loading.attr="disabled" wire:target="refresh">
                <span wire:loading wire:target="refresh">Loading…</span>
                <span wire:loading.remove wire:target="refresh">Refresh</span>
            </x-filament::button>
        </div>
        @foreach (['accounts' => 'Accounts', 'traffic' => 'Traffic', 'adverts' => 'Advertising', 'content' => 'Content and discovery', 'jobs' => 'Jobs', 'marketplace' => 'Marketplace', 'payments' => 'Payments'] as $categoryKey => $heading)
            @php $metrics = array_values(array_filter($summary['metrics'] ?? [], fn ($metric) => $metric['category'] === $categoryKey)); @endphp
            @if ($metrics)
                <section>
                    <h2 class="mb-2 text-base font-semibold">{{ $heading }}</h2>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-4">
                        @foreach ($metrics as $metric)
                            <div class="flex min-w-0 flex-col rounded-xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $metric['label'] }}</div>
                                <div class="mt-1 text-xl font-semibold tabular-nums">{{ ($metric['supported'] ?? false) ? number_format((int) $metric['value']) : 'N/A' }}</div>
                                @if (!empty($metric['reason']))<details class="mt-1 text-xs text-gray-500 dark:text-gray-400"><summary class="cursor-pointer">Why unavailable</summary><p class="mt-1">{{ $metric['reason'] }}</p></details>@endif
                                @if (($metric['supported'] ?? false) && count($metric['daily'] ?? []) > 1)
                                    @php $max = max(1, ...array_column($metric['daily'], 'value')); @endphp
                                    <div class="mt-auto flex h-8 items-end gap-px pt-2" role="img" aria-label="{{ $metric['label'] }} daily trend">
                                        @foreach ($metric['daily'] as $day)<span class="min-w-0 flex-1 rounded-t bg-primary-500 dark:bg-primary-400" style="height: {{ max(2, round($day['value'] / $max * 100)) }}%" title="{{ $day['date'] }}: {{ $day['value'] }}"></span>@endforeach
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        @endforeach
        @if ($category === '' || $category === 'adverts')
        <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <h2 class="font-semibold">Lifetime advert counters <span class="text-xs font-normal text-gray-500">(not date filtered)</span></h2>
            <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                @foreach ($summary['lifetime_counters'] ?? [] as $counter)
                    <div><div class="text-xs text-gray-500 dark:text-gray-400">{{ $counter['label'] }}</div><div class="text-lg font-semibold tabular-nums">{{ $counter['supported'] ? number_format($counter['value']) : 'N/A' }}</div><div class="text-xs text-gray-500 dark:text-gray-400" title="{{ $counter['caveat'] ?? '' }}">{{ $counter['reason'] ?? '' }}</div></div>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-gray-500">Some view/click counters may include duplicate route calls. These are not summed into dated advert events.</p>
        </section>
        @endif
        <div class="grid gap-4 lg:grid-cols-2">
            @if ($category === '' || $category === 'content')
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"><h2 class="font-semibold">Posts by category</h2>
                @forelse ($summary['categories'] ?? [] as $row)<div class="flex justify-between gap-3 border-b border-gray-100 py-2 text-sm dark:border-gray-800"><span>{{ ucfirst($row['category']) }}</span><span>{{ number_format($row['value']) }}</span></div>@empty<p class="mt-2 text-sm text-gray-500">N/A for this platform filter or no supported source.</p>@endforelse
            </section>
            @endif
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"><h2 class="font-semibold">Recent activity</h2>
                @forelse ($summary['recent_activity'] ?? [] as $event)<div class="flex flex-wrap justify-between gap-2 border-b border-gray-100 py-2 text-sm dark:border-gray-800"><span>{{ str_replace('_', ' ', ucfirst($event['event_type'])) }} · {{ $event['platform'] ?? 'unknown' }} @if ($event['country'])· {{ $event['country'] }}@endif</span><time class="text-xs text-gray-500">{{ $event['created_at'] }}</time></div>@empty<p class="mt-2 text-sm text-gray-500">No activity recorded.</p>@endforelse
            </section>
        </div>
        <p class="text-xs text-gray-500">Platform sessions and traffic visits both count distinct traffic session IDs in the range; active users instead count distinct customer actors. App traffic pageviews are N/A when no app page-event source exists.</p>
    </div>
</x-filament-panels::page>
