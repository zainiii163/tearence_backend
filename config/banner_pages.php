<?php

/**
 * Which banner categories are relevant to which part of the site.
 * A page that is not listed here shows banners from every category.
 */
return [
    'pages' => [
        'jobs' => ['jobs-recruitment', 'business-finance'],
        'property' => ['real-estate'],
        'vehicles' => ['vehicles'],
        'resorts-travel' => ['travel-resorts', 'food-hospitality'],
        'books' => ['books-authors'],
        'services' => ['services', 'business-finance'],
        'events-venues' => ['events', 'food-hospitality'],
        'buy-sell' => ['tech-electronics', 'technology', 'fashion-beauty', 'fashion-style'],
        'funding' => ['business-finance'],
        'business' => ['business-finance', 'services'],
    ],

    // Banner sizes that fit each position
    'sizes' => [
        'side' => ['160x600', '300x250', '1080x1080'],
        'top' => ['728x90', '970x250', '468x60'],
        'bottom' => ['728x90', '970x250', '468x60'],
    ],

    // Higher shows first
    'tier_weight' => ['sponsored' => 4, 'network_boost' => 4, 'promoted' => 3, 'featured' => 2, 'standard' => 1],
];
