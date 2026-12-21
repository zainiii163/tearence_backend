<x-filament-panels::page>
    <style>html:not(.dark) .analytics-page, html:not(.dark) .analytics-page h2, html:not(.dark) .analytics-page h3, html:not(.dark) .analytics-page .text-xl, html:not(.dark) .analytics-page .text-lg { color: #111827 !important; } html:not(.dark) .analytics-page .text-gray-500 { color: #6b7280 !important; }</style>
    <div class="analytics-page space-y-5 text-gray-900 dark:text-gray-100">
        <p class="text-sm text-gray-500">Search uses the existing privacy-safe troubleshooting controller. Mobile numbers and sensitive activity fields remain masked.</p>
        <form wire:submit="search" class="flex max-w-xl flex-wrap gap-3">
            <input wire:model="query" minlength="2" required aria-label="Search customers" class="fi-input min-w-0 flex-1 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800" placeholder="Email, name, username, phone, or customer ID">
            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="search">
                <span wire:loading wire:target="search">Searching…</span>
                <span wire:loading.remove wire:target="search">Search</span>
            </x-filament::button>
        </form>
        @if ($error)<div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700">{{ $error }}</div>@endif
        @if ($results)
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($results as $customer)
                    <article class="min-w-0 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                        <div class="font-semibold">{{ $customer['name'] ?: 'Unnamed' }} <span class="text-xs font-normal text-gray-500">#{{ $customer['customer_id'] }}</span></div>
                        <div class="break-all text-sm">{{ $customer['email'] }}</div>
                        <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $customer['username'] ?: 'No username' }} · {{ $customer['mobile'] ?: 'No phone' }}</div>
                        <div class="mt-2 text-sm">{{ $customer['account_type'] ?: 'N/A' }} · {{ $customer['status'] ?: 'N/A' }} · {{ $customer['role'] ?: 'N/A' }}</div>
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Email {{ $customer['verification']['email'] ? 'verified' : 'unverified' }} · Phone {{ $customer['verification']['phone'] ? 'verified' : 'unverified' }} · KYC {{ $customer['verification']['kyc_status'] ?: 'N/A' }}</div>
                        <x-filament::button size="sm" class="mt-3" wire:click="showCustomer({{ (int) $customer['customer_id'] }})">View activity</x-filament::button>
                    </article>
                @endforeach
            </div>
        @endif
        @if ($selected)
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                <h2 class="font-semibold">{{ $selected['customer']['name'] ?: 'Customer' }} · account summary</h2>
                <p class="mt-1 break-all text-sm">{{ $selected['customer']['email'] }} · {{ $selected['customer']['mobile'] ?: 'No phone' }}</p>
                <p class="mt-1 text-sm">Status: {{ $selected['customer']['status'] ?: 'N/A' }} · Type: {{ $selected['customer']['account_type'] ?: 'N/A' }} · Failed operations: {{ $selected['failed_operations_count'] }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">Email {{ $selected['verification']['email_verified'] ? 'verified' : 'unverified' }} · Phone {{ $selected['verification']['phone_verified'] ? 'verified' : 'unverified' }} · KYC {{ $selected['verification']['kyc_status'] ?: 'N/A' }}</p>
                <h3 class="mt-4 font-semibold">Activity timeline <span class="text-xs font-normal text-gray-500">({{ $pagination['total'] ?? count($timeline) }} records · page {{ $timelinePage }})</span></h3>
                @forelse ($timeline as $event)
                    <div class="border-t border-gray-100 py-2 text-sm dark:border-gray-800">
                        <div class="flex flex-wrap justify-between gap-2"><span class="font-medium">{{ str_replace('_', ' ', ucfirst($event['event_type'])) }} · {{ $event['source'] }}</span><time class="text-xs text-gray-500">{{ $event['created_at'] }}</time></div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $event['platform'] ?: 'N/A' }} · {{ $event['country'] ?: 'Location N/A' }} @if ($event['http_status'])· HTTP {{ $event['http_status'] }}@endif @if ($event['error_summary'])· {{ $event['error_summary'] }}@endif</div>
                    </div>
                @empty<p class="mt-2 text-sm text-gray-500">No activity recorded.</p>@endforelse
                @if (($pagination['total'] ?? 0) > 10)
                    <nav aria-label="Timeline pages" class="mt-3 flex items-center gap-3 text-sm">
                        <x-filament::button size="sm" color="gray" wire:click="changeTimelinePage({{ $timelinePage - 1 }})" :disabled="$timelinePage <= 1">Previous</x-filament::button>
                        <span>Page {{ $timelinePage }} of {{ (int) ceil($pagination['total'] / 10) }}</span>
                        <x-filament::button size="sm" color="gray" wire:click="changeTimelinePage({{ $timelinePage + 1 }})" :disabled="$timelinePage >= ceil($pagination['total'] / 10)">Next</x-filament::button>
                    </nav>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
