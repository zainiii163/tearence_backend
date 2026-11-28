<?php

return [
    'origin' => 'https://worldwideadverts.info',
    // The original Buy & Sell renderer remains in place alongside the other marketplaces.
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
    'service_aliases' => ['advertising' => 'digital-marketing', 'ppc' => 'google-ads', 'logo-brand-identity' => 'branding', 'logo-icon-design' => 'logo-design', 'logo-redesign' => 'logo-design', 'wordpress-themes' => 'wordpress', 'wordpress-plugins' => 'wordpress', 'wordpress-customization' => 'wordpress', 'ghostwriting' => 'book-writing', 'proofreading' => 'book-editing', 'it-computing' => 'programming-tech', 'marketing-seo' => 'seo', 'photography-video' => 'video-animation'],
    'book_genres' => ['Fiction', 'Non-Fiction', 'Romance', 'Mystery', 'Sci-Fi', 'Biography', 'History', 'Self-Help', 'Business', 'Programming', 'Fantasy', 'Thriller', 'Education', 'Textbook', 'Children', 'Poetry'],
    'categories' => [
        'buy-sell' => \App\Models\BuySellCategory::class,
        'classifieds-ads' => \App\Models\BuySellCategory::class,
        'services' => \App\Models\ServiceCategory::class,
        'books' => \App\Models\BookCategory::class,
        'vehicles' => \App\Models\VehicleCategory::class,
        'property' => \App\Models\PropertyCategory::class,
    ],
];
