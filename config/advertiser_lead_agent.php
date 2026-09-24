<?php

return [
    'enabled' => env('ADVERTISER_LEAD_AGENT_ENABLED', true),

    'provider' => env('ADVERTISER_LEAD_AGENT_PROVIDER', env('VIDEO_AD_AGENT_PROVIDER', 'openai')),

    'openai_api_key' => env('OPENAI_API_KEY'),
    'openai_model' => env('ADVERTISER_LEAD_AGENT_MODEL', env('OPENAI_MODEL', 'gpt-4o-mini')),

    'anthropic_api_key' => env('ANTHROPIC_API_KEY'),
    'anthropic_model' => env('ANTHROPIC_MODEL', 'claude-3-5-sonnet-20241022'),

    // Soft daily spend guard (approximate USD). Soft-fails to mock after cap.
    'daily_spend_cap_usd' => (float) env('ADVERTISER_LEAD_DAILY_SPEND_CAP', 25),

    // Rate limits (messages per hour per IP)
    'message_throttle_per_hour' => (int) env('ADVERTISER_LEAD_MSG_THROTTLE', 20),

    'sales_alert_email' => env('ADVERTISER_LEAD_SALES_EMAIL', env('MAIL_FROM_ADDRESS')),
    'hot_lead_threshold' => 70,

    'frontend_base_url' => env('FRONTEND_URL', 'https://worldwideadverts.info'),

    'follow_up_days' => [
        'day2' => 2,
        'day5' => 5,
    ],
];
