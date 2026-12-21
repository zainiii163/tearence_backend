<?php

/**
 * First-party traffic analytics configuration.
 *
 * This is intentionally site-agnostic so the same pipeline can be reused on
 * other WWA websites: only the category map and retention window differ.
 */
return [
    // Events older than this are removed by `php artisan traffic:prune`.
    'retention_days' => (int) env('TRAFFIC_RETENTION_DAYS', 90),

    // Upper bound for a custom date range on the admin dashboard.
    'max_range_days' => 366,

    // Paths that are never counted as public website traffic.
    'excluded_prefixes' => [
        '/admin',
        '/api',
        '/dashboard',
        '/Login',
        '/login',
        '/register',
        '/signup',
        '/verify-email',
        '/reset-password',
        '/account',
        '/messages',
        '/kyc-verification',
    ],

    // Substring match (case-insensitive) against the User-Agent.
    'bot_patterns' => [
        'bot', 'crawler', 'spider', 'slurp', 'bingpreview', 'facebookexternalhit',
        'headlesschrome', 'lighthouse', 'pagespeed', 'gtmetrix', 'pingdom', 'uptime',
        'curl', 'wget', 'python-requests', 'go-http-client', 'java/', 'phantomjs',
        'selenium', 'playwright', 'puppeteer', 'postman', 'axios/',
    ],

    // Longest matching prefix wins. "/" is the fallback for the homepage.
    'categories' => [
        '/jobs' => 'jobs',
        '/job-seekers' => 'jobs',
        '/businesses-for-sale' => 'business',
        '/business' => 'business',
        '/stores' => 'stores',
        '/store' => 'stores',
        '/buy-sell' => 'classifieds',
        '/classifieds-ads' => 'classifieds',
        '/classified' => 'classifieds',
        '/property' => 'property',
        '/real-estate' => 'property',
        '/vehicles' => 'vehicles',
        '/vehicle' => 'vehicles',
        '/services' => 'services',
        '/books' => 'books',
        '/book' => 'books',
        '/funding' => 'funding',
        '/donations' => 'donations',
        '/charities' => 'donations',
        '/events-venues' => 'events',
        '/resorts-travel' => 'travel',
        '/travel' => 'travel',
        '/resorts' => 'travel',
        '/images' => 'images',
        '/stock-images' => 'images',
        '/software' => 'software',
        '/code' => 'software',
        '/affiliates' => 'affiliate',
        '/affiliate' => 'affiliate',
        '/adverts' => 'adverts',
        '/sponsored' => 'adverts',
        '/promoted' => 'adverts',
        '/banner' => 'adverts',
        '/featured' => 'adverts',
        '/paid-adverts' => 'adverts',
        '/communities' => 'community',
        '/community' => 'community',
        '/blog' => 'blog',
        '/help' => 'support',
        '/support' => 'support',
        '/about' => 'support',
        '/' => 'home',
    ],
];
