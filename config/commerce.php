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

    // Ebook download links (Clive, Dec 2026): each buyer's link works this many times and
    // for this many days. Every copy is stamped with the buyer's name and email.
    'book_download_limit' => (int) env('BOOK_DOWNLOAD_LIMIT', 5),
    'book_download_days' => (int) env('BOOK_DOWNLOAD_DAYS', 30),

    // pdftotext (poppler) for turning bookwritting.com PDFs into EPUBs.
    'pdftotext_path' => env('PDFTOTEXT_PATH', 'pdftotext'),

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