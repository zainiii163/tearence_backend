<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Platform marketplace take-rate
    |--------------------------------------------------------------------------
    | Listing / advert fees (paid, promoted, featured, sponsored) → 100% WWA.
    | Product sales (books, buy-sell, images, services, templates) → buyer pays
    | WWA checkout; PLATFORM_FEE_PERCENT stays with WWA; remainder credited to
    | the seller and withdrawable via seller marketplace crypto payouts.
    | Platform-owned products (no seller: WWA's own templates and software) → 100% WWA.
    | Default admin fee is 10%; category overrides are listed below.
    */
    'platform_fee_percent' => (float) env('PLATFORM_FEE_PERCENT', 10),

    /*
    | Per-category take-rate overriding platform_fee_percent (category keys from
    | MarketplaceCategoryMap). Freelance services: 10% admin fee (Clive, Oct 2026).
    */
    'category_fee_percent' => [
        // Online stores, including individual sellers: 3% admin fee (Clive, Dec 2026).
        'stores' => 3,
        'services' => (float) env('SERVICES_FEE_PERCENT', 10),
        // Software sold in the Software & Code marketplace: 10% admin fee (Clive, Nov 2026).
        'software' => (float) env('SOFTWARE_FEE_PERCENT', 10),
    ],
];