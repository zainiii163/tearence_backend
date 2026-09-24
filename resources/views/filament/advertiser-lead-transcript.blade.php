@php
    $lead = null;
    if (isset($getRecord) && is_callable($getRecord)) {
        $lead = $getRecord();
    } elseif (isset($record)) {
        $lead = $record;
    }
    $conversation = $lead?->latestConversation;
    $messages = $conversation ? $conversation->messages()->orderBy('id')->get() : collect();
@endphp

@if ($messages->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No messages yet.</p>
@else
    <div class="space-y-3 max-h-[480px] overflow-y-auto">
        @foreach ($messages as $message)
            <div @class([
                'rounded-lg border p-3 text-sm',
                'bg-primary-50 border-primary-200 dark:bg-primary-900/20' => $message->role === 'assistant',
                'bg-gray-50 border-gray-200 dark:bg-gray-800' => $message->role === 'user',
            ])>
                <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-gray-500">
                    {{ $message->role }} · {{ optional($message->created_at)->format('M j, H:i') }}
                </div>
                <div class="whitespace-pre-wrap text-gray-900 dark:text-gray-100">{{ $message->content }}</div>
            </div>
        @endforeach
    </div>
@endif
