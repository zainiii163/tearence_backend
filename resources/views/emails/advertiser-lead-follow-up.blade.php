<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $subjectLine }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #0f172a; line-height: 1.5; max-width: 640px; margin: 0 auto; padding: 24px;">
    <p>Hello{{ $lead->name ? ' ' . e($lead->name) : '' }},</p>

    @if ($followUpType === 'day0_recap')
        <p>Thanks for chatting with Worldwide Adverts. Here is a short recap of advertising options that fit what you shared.</p>
    @elseif ($followUpType === 'day2_faq')
        <p>Quick follow-up from Worldwide Adverts — common questions from businesses starting to advertise with us:</p>
        <ul>
            <li>You can start with a free or low-cost listing and upgrade later.</li>
            <li>Featured and promoted placements get more visibility across marketplace hubs.</li>
            <li>Our team can help pick the right category and geo targeting.</li>
        </ul>
    @else
        <p>Ready to go live? Reply to this email or create a business account to publish your first advert on Worldwide Adverts.</p>
    @endif

    @if ($summary)
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px; margin: 16px 0;">
            <p style="margin: 0; white-space: pre-wrap;">{{ $summary }}</p>
        </div>
    @endif

    @if (!empty($packages))
        <p style="font-weight: bold;">Recommended packages</p>
        @foreach ($packages as $package)
            <div style="border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; margin: 8px 0;">
                <p style="margin: 0 0 4px; font-weight: bold;">{{ $package['name'] ?? 'Package' }}</p>
                <p style="margin: 0 0 4px; color: #475569; font-size: 14px;">
                    ${{ number_format((float) ($package['price_usd'] ?? 0), 0) }}
                    @if (!empty($package['duration_days']))
                        · {{ $package['duration_days'] }} days
                    @endif
                </p>
                @if (!empty($package['description']))
                    <p style="margin: 0 0 8px; font-size: 14px;">{{ $package['description'] }}</p>
                @endif
                @if (!empty($package['cta_url']))
                    <a href="{{ rtrim(config('advertiser_lead_agent.frontend_base_url'), '/') . $package['cta_url'] }}" style="color: #0f766e;">Get started</a>
                @endif
            </div>
        @endforeach
    @endif

    <p style="margin-top: 24px;">
        <a href="{{ rtrim(config('advertiser_lead_agent.frontend_base_url'), '/') }}/register?type=business" style="display: inline-block; background: #0f766e; color: #fff; text-decoration: none; padding: 10px 16px; border-radius: 6px;">Create business account</a>
    </p>

    <p style="color: #64748b; font-size: 12px; margin-top: 32px;">
        You received this because you asked for an advertising recap from Worldwide Adverts.
        <a href="{{ $unsubscribeUrl }}" style="color: #64748b;">Unsubscribe</a>
    </p>
    <p>— Worldwide Adverts</p>
</body>
</html>
