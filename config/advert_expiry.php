<?php

/**
 * How long adverts stay live, by plan (Clive, Nov 2026).
 *
 * Adverts older than their limit are switched off (never deleted) by `ads:expire-by-plan`.
 * Members renew them from Dashboard > My adverts, which counts as a post against their allowance.
 * Existing adverts start their clock on `starts_on`, so nothing disappears overnight.
 */
return [
    'starts_on' => env('ADVERT_EXPIRY_STARTS_ON', '2026-11-04'),

    // Platform accounts whose adverts never expire (e.g. the WWA Books Collection owned by the admin account)
    'exempt_emails' => array_filter(array_map('trim', explode(',', (string) env('ADVERT_EXPIRY_EXEMPT_EMAILS', 'admin@worldwideadverts.info')))),

    // free_days = no subscription; subscriber_days = active subscription (null = until sold)
    'groups' => [
        'general' => ['free_days' => 7, 'subscriber_days' => 30],
        'jobs' => ['free_days' => 30, 'subscriber_days' => 30],
        'stock' => ['free_days' => 30, 'subscriber_days' => null],
    ],

    // Keys match App\Services\UserAdvertInventoryService types.
    // owner: customer = customer.customer_id, users = users.user_id (linked by email)
    // on = values while live, off = values once expired (columns the public pages already filter on)
    'tables' => [
        'ads' => ['group' => 'general', 'table' => 'listing', 'pk' => 'listing_id', 'owner' => 'customer', 'owner_column' => 'customer_id', 'on' => ['status' => 'active'], 'off' => ['status' => 'expired']],
        'services' => ['group' => 'general', 'table' => 'services', 'pk' => 'id', 'owner' => 'users', 'owner_column' => 'user_id', 'on' => ['status' => 'active'], 'off' => ['status' => 'paused']],
        'buy-sell' => ['group' => 'general', 'table' => 'buysell_adverts', 'pk' => 'id', 'owner' => 'customer', 'owner_column' => 'user_id', 'on' => ['status' => 'active'], 'off' => ['status' => 'paused'], 'extend' => 'expires_at'],
        'books' => ['group' => 'general', 'table' => 'books', 'pk' => 'id', 'owner' => 'users', 'owner_column' => 'user_id', 'on' => ['status' => 'active'], 'off' => ['status' => 'inactive'], 'extend' => 'expires_at'],
        'events-venues' => ['group' => 'general', 'table' => 'events_venues_adverts', 'pk' => 'id', 'owner' => 'customer', 'owner_column' => 'user_id', 'on' => ['status' => 'active'], 'off' => ['status' => 'expired'], 'extend' => 'expires_at'],
        'resorts-travel' => ['group' => 'general', 'table' => 'resorts_travel_adverts', 'pk' => 'id', 'owner' => 'customer', 'owner_column' => 'user_id', 'on' => ['is_active' => 1], 'off' => ['is_active' => 0]],
        'jobs' => ['group' => 'jobs', 'table' => 'jobs', 'pk' => 'id', 'owner' => 'customer', 'owner_column' => 'user_id', 'on' => ['is_active' => 1], 'off' => ['is_active' => 0], 'extend' => 'expires_at'],
        'job-seekers' => ['group' => 'jobs', 'table' => 'job_seekers', 'pk' => 'id', 'owner' => 'users', 'owner_column' => 'user_id', 'on' => ['is_active' => 1], 'off' => ['is_active' => 0]],
        'properties' => ['group' => 'stock', 'table' => 'properties', 'pk' => 'id', 'owner' => 'customer', 'owner_column' => 'user_id', 'on' => ['active' => 1], 'off' => ['active' => 0], 'sold_column' => 'sale_status'],
        'vehicles' => ['group' => 'stock', 'table' => 'vehicles', 'pk' => 'id', 'owner' => 'customer', 'owner_column' => 'user_id', 'on' => ['is_active' => 1], 'off' => ['is_active' => 0], 'extend' => 'expires_at', 'sold_column' => 'sale_status'],
    ],
];
