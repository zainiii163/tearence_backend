<?php

return [
    // Activity ledger retention (pruned by `platform:prune-activity`).
    'retention_days' => (int) env('PLATFORM_ACTIVITY_RETENTION_DAYS', 180),

    // Cache approximate IP location; never store the raw IP in the ledger.
    'geo_cache_seconds' => (int) env('PLATFORM_ACTIVITY_GEO_CACHE', 3600),

    'max_metadata_bytes' => 4000,

    // Mutating-request logging (auth, posting and account actions).
    'record_mutations' => (bool) env('PLATFORM_ACTIVITY_RECORD_MUTATIONS', true),

    'excluded_prefixes' => [
        'admin/',
        'traffic/',
        'chat/',
        'messages/',
        'payment/',
        'paypal/',
        'stripe/',
        'crypto/',
        'auth/login',
    ],

    // Generic term keys used on any public result endpoint.
    'search_query_keys' => ['q', 'query', 'search', 'keyword', 'term'],

    // Never counted as public submitted searches.
    'search_excluded_prefixes' => [
        'admin/', 'auth/', 'notifications/', 'chat/', 'messages/', 'payment/',
        'paypal/', 'stripe/', 'crypto/', 'traffic/',
    ],
    'search_excluded_fragments' => ['suggestion', 'popular', 'trending', 'autocomplete'],

    // Explicit keys for endpoints whose term parameter is unusual. Other public
    // endpoints use search_query_keys. First pages only; hash and length only.
    'submitted_search_paths' => [
        'search/services' => ['query'],
        'search/listings' => ['q'],
        'affiliates/search' => ['q'],
        'authors/search' => ['q'],
        'featured-adverts/search' => ['q'],
        'services-solutions/search' => ['search'],
        'buysell/search' => ['search', 'q'],
    ],

    'posting_prefixes' => [
        'post', 'business', 'jobs', 'job-', 'property', 'vehicles', 'books',
        'funding', 'donations', 'services', 'events', 'venues', 'affiliate',
        'store', 'buysell', 'buy-sell', 'customer', 'profile', 'kyc',
        'subscription',
    ],
];
