<?php

namespace Database\Seeders;

use App\Models\ClassifiedAd;
use App\Models\CustomerBusiness;
use Illuminate\Database\Seeder;

/**
 * Clive, Nov 2026: the Classifieds board was empty. Live starter notices posted by
 * MGNIT LTD, MGNIT GAMING LTD and Book Writting Ltd, using each business's own contact details.
 * They stay up for a year (member notices still last 3 days). Safe to re-run: matched by owner and title.
 */
class ClassifiedsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $notices = [
            'MGNIT LTD' => [
                ['services', 'Websites and web apps built to order',
                    "MGNIT LTD designs and builds business websites, online shops and web apps.\nFixed-price packages, hosting and domains included. Message us for a free quote."],
                ['services', 'Mobile app development for iPhone and Android',
                    "Have an app idea? MGNIT LTD builds, tests and publishes mobile apps for small businesses and start-ups.\nFree 30 minute call to scope your project."],
                ['services', 'Logo and graphic design',
                    "Logos, brand packs, flyers and social media graphics from our design team.\nQuick turnaround, unlimited small revisions."],
                ['services', 'Web hosting and domain names',
                    "Reliable web hosting, domain registration and email set up for your business.\nWe move existing sites across for free."],
                ['jobs', 'Junior web developer wanted',
                    "MGNIT LTD is looking for a junior web developer (HTML, CSS, JavaScript, some PHP).\nRemote, flexible hours. Send your CV and a link to your work."],
            ],
            'MGNIT GAMING LTD' => [
                ['notices', 'Play free online games at mgnitgaming.com',
                    "Arcade, puzzle and action games, free to play in your browser. No download needed.\nNew games added regularly."],
                ['wanted', 'Wanted: game testers',
                    "MGNIT GAMING LTD needs players to test new browser games and report bugs.\nFlexible, work from home. Email us with a short note about the games you enjoy."],
                ['services', 'Advertise your brand on a games site',
                    "Reach players with banner and sponsored placements on mgnitgaming.com.\nContact us for rates and audience details."],
                ['notices', 'Follow MGNIT Gaming on Facebook',
                    "New releases, tips and community news. Follow our page and tell us which game you want next."],
            ],
            'Book Writting Ltd' => [
                ['services', 'Ghostwriting and self-publishing help',
                    "Book Writting Ltd helps authors write, edit and publish their books.\nFrom first draft to ebook and print. Visit bookwritting.com for packages."],
                ['for_sale', 'Ebooks and audiobooks for sale',
                    "Browse ebooks and audiobooks from our authors at bookwritting.com and on WWA Books.\nInstant download."],
                ['services', 'Book editing and proofreading',
                    "Careful line edits and proofreads for novels, memoirs and non-fiction.\nSend a sample chapter for a free assessment."],
                ['wanted', 'Wanted: authors for a new anthology',
                    "We are collecting short stories and essays for a new anthology.\nEmail your pitch with a short sample. Published authors and first-timers welcome."],
                ['notices', 'Writing courses for beginners',
                    "Learn how to plan, write and publish your first book with our online courses.\nSee bookwritting.com for dates and prices."],
            ],
        ];

        $created = 0;
        foreach ($notices as $businessName => $items) {
            $business = CustomerBusiness::where('business_name', $businessName)->first();
            if (! $business) {
                $this->command?->warn("Skipped {$businessName}: business not found.");

                continue;
            }

            foreach ($items as $i => [$category, $title, $body]) {
                $ad = ClassifiedAd::firstOrNew(['customer_id' => $business->customer_id, 'title' => $title]);
                $ad->forceFill([
                    'body' => $body,
                    'category' => $category,
                    'contact_name' => $business->business_name,
                    'contact_email' => $business->business_email,
                    'contact_phone' => null,
                    'country' => 'United Kingdom',
                    'city' => $business->city ?: null,
                    'status' => 'active',
                    'expires_at' => now()->addYear(),
                    'created_at' => $ad->exists ? $ad->created_at : now()->subHours(($i + 1) * 3),
                ])->save();
                $created++;
            }
        }

        $this->command?->info("Classified demo notices live: {$created}");
    }
}
