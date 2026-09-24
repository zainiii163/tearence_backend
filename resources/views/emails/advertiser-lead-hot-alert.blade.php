<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Hot advertiser lead</title>
</head>
<body style="font-family: Arial, sans-serif; color: #0f172a; line-height: 1.5; max-width: 640px; margin: 0 auto; padding: 24px;">
    <p><strong>Hot advertiser lead</strong> — score {{ $lead->lead_score }} ({{ $lead->intent_band }})</p>

    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px; margin: 16px 0;">
        <p style="margin: 0 0 8px;"><strong>Name:</strong> {{ $lead->name ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Email:</strong> {{ $lead->email ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Business:</strong> {{ $lead->business_name ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Industry:</strong> {{ $lead->industry ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Audience:</strong> {{ $lead->target_audience ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Location:</strong> {{ $lead->location ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Budget:</strong> {{ $lead->budget_band ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Goals:</strong> {{ $lead->goals ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Timeline:</strong> {{ $lead->timeline ?: '—' }}</p>
        <p style="margin: 0 0 8px;"><strong>Next action:</strong> {{ $lead->next_action ?: '—' }}</p>
        <p style="margin: 0;"><strong>Source page:</strong> {{ $lead->source_page ?: '—' }}</p>
    </div>

    @if ($lead->ai_summary)
        <p style="white-space: pre-wrap;">{{ $lead->ai_summary }}</p>
    @endif

    <p style="color: #64748b; font-size: 13px;">Open Filament → Advertiser Leads to view the full transcript.</p>
</body>
</html>
