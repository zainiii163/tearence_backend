<?php

return [
    'origin' => 'https://worldwideadverts.info',
    // Only this existing marketplace receives initial HTML in the rendering pilot.
    'pilot' => 'buy-sell',
    'hubs' => [
        'buy-sell' => 'Buy & Sell', 'classifieds-ads' => 'Classified Ads',
        'jobs' => 'Jobs', 'property' => 'Property', 'vehicles' => 'Vehicles',
        'services' => 'Services', 'books' => 'Books', 'business' => 'Businesses',
        'businesses-for-sale' => 'Businesses for Sale', 'events-venues' => 'Events & Venues',
        'resorts-travel' => 'Resorts & Travel', 'funding' => 'Funding', 'donations' => 'Donations',
        'paid-adverts' => 'Paid Adverts', 'sponsored-adverts' => 'Sponsored Adverts',
        'featured-adverts' => 'Featured Adverts', 'promoted-adverts' => 'Promoted Adverts',
        'stores' => 'Stores', 'software' => 'Software', 'images' => 'Images',
        'affiliates' => 'Affiliates', 'blog' => 'Blog',
    ],
    'listings' => [
        'item' => [\App\Models\BuySellAdvert::class, 'buy-sell'],
        'jobs' => [\App\Models\Job::class, 'jobs'],
        'property' => [\App\Models\Property::class, 'property'],
        'vehicles' => [\App\Models\Vehicle::class, 'vehicles'],
        'services' => [\App\Models\Service::class, 'services'],
        'books' => [\App\Models\Book::class, 'books'],
    ],
    'categories' => [
        'buy-sell' => \App\Models\BuySellCategory::class,
        'classifieds-ads' => \App\Models\BuySellCategory::class,
        'services' => \App\Models\ServiceCategory::class,
        'books' => \App\Models\BookCategory::class,
        'vehicles' => \App\Models\VehicleCategory::class,
        'property' => \App\Models\PropertyCategory::class,
    ],
];
