<?php

namespace App\Console\Commands;

use App\Models\BusinessTemplate;
use App\Models\CustomerBusiness;
use Illuminate\Console\Command;

/**
 * Puts MGNIT LTD's and MGNIT GAMING LTD's own software on sale in the Software & Code marketplace.
 * They sell through the normal checkout, so the 10% admin fee and the seller earnings apply as for anyone.
 *
 * php artisan software:seed-mgnit
 */
class SeedMgnitSoftwareCommand extends Command
{
    protected $signature = 'software:seed-mgnit';

    protected $description = 'List simple MGNIT LTD and MGNIT GAMING LTD software for sale (safe to run again)';

    private const PRODUCTS = [
        'MGNIT LTD' => [
            [
                'slug' => 'mgnit-invoice-maker',
                'title' => 'MGNIT Invoice Maker',
                'blurb' => 'Make and print professional invoices in your browser. No installation.',
                'description' => 'Add your details, line items and tax, then print or save the invoice as a PDF. Works offline in any browser. Single business licence.',
                'category_slug' => 'tools',
                'price' => 12,
                'file' => '/templates/invoice-maker.html',
            ],
            [
                'slug' => 'mgnit-customer-tracker',
                'title' => 'MGNIT Customer Tracker',
                'blurb' => 'Keep leads and customers in one searchable list. Export to CSV.',
                'description' => 'A simple customer list with status (lead, contacted, customer, lost), notes, search and CSV export. Data stays in your own browser. Single business licence.',
                'category_slug' => 'tools',
                'price' => 15,
                'file' => '/templates/customer-tracker.html',
            ],
        ],
        'MGNIT GAMING LTD' => [
            [
                'slug' => 'mgnit-memory-match',
                'title' => 'MGNIT Memory Match Game',
                'blurb' => 'A 16-card memory game that runs in the browser. Keeps your best score.',
                'description' => 'Flip cards and match the pairs in as few moves as you can. One HTML file you can add to your own website. Personal or single website licence.',
                'category_slug' => 'javascript',
                'price' => 10,
                'file' => '/templates/memory-match.html',
            ],
            [
                'slug' => 'mgnit-slide-puzzle',
                'title' => 'MGNIT Slide Puzzle Game',
                'blurb' => 'The classic 15-tile sliding puzzle for your website or app.',
                'description' => 'Shuffle and slide the numbered tiles into order. One HTML file with no libraries. Personal or single website licence.',
                'category_slug' => 'javascript',
                'price' => 12,
                'file' => '/templates/slide-puzzle.html',
            ],
        ],
    ];

    public function handle(): int
    {
        $missing = false;
        foreach (self::PRODUCTS as $businessName => $products) {
            $business = CustomerBusiness::where('business_name', $businessName)->orderBy('id')->first();
            if (! $business) {
                $this->error("Business '{$businessName}' not found.");
                $missing = true;
                continue;
            }

            foreach ($products as $p) {
                if (! is_file(resource_path('software/'.basename($p['file'])))) {
                    $this->error('File missing: '.$p['file']);
                    $missing = true;
                    continue;
                }

                BusinessTemplate::updateOrCreate(
                    ['slug' => $p['slug']],
                    [
                        'user_id' => $business->customer_id,
                        'seller_name' => $business->business_name,
                        'title' => $p['title'],
                        'blurb' => $p['blurb'],
                        'description' => $p['description'],
                        'vertical' => 'software',
                        'category_slug' => $p['category_slug'],
                        'headline' => 'Software for sale',
                        'price' => $p['price'],
                        'currency' => 'USD',
                        'template_type' => 'Vanilla JS',
                        'file_url' => $p['file'],
                        'status' => 'active',
                        'is_catalog' => false,
                    ]
                );
                $this->info("{$businessName}: {$p['title']} (\${$p['price']})");
            }
        }

        return $missing ? self::FAILURE : self::SUCCESS;
    }
}
