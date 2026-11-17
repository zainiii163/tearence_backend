<?php

namespace Database\Seeders;

use App\Models\CustomerBusiness;
use App\Models\Job;
use Illuminate\Database\Seeder;

/**
 * Clive, Nov 2026: demo posts become live posts under the three real businesses.
 * - The six demo vacancies belong to MGNIT GAMING LTD, so each has a real company page.
 * - The seeded demo business listings (ids 4-34 and 51-98) are owned by MGNIT LTD,
 *   MGNIT GAMING LTD or Book Writting Ltd, split by category.
 * Safe to re-run. Real sign-ups (ids 35-50) are not touched.
 */
class LiveDemoOwnershipSeeder extends Seeder
{
    private const DEMO_JOB_SLUG_PREFIXES = [
        'senior-frontend-developer',
        'product-manager-marketplace',
        'customer-success-lead',
        'ux-designer',
        'b2b-sales-executive',
        'operations-coordinator',
    ];

    public function run(): void
    {
        $mgnit = CustomerBusiness::where('business_name', 'MGNIT LTD')->first();
        $gaming = CustomerBusiness::where('business_name', 'MGNIT GAMING LTD')->first();
        $books = CustomerBusiness::where('business_name', 'Book Writting Ltd')->first();

        if (! $mgnit || ! $gaming || ! $books) {
            $this->command?->warn('LiveDemoOwnershipSeeder skipped: one of the three businesses is missing.');

            return;
        }

        $this->assignJobs($gaming);
        $this->assignBusinesses($mgnit, $gaming, $books);
    }

    private function assignJobs(CustomerBusiness $employer): void
    {
        $jobs = Job::query()
            ->where(function ($q) {
                foreach (self::DEMO_JOB_SLUG_PREFIXES as $prefix) {
                    $q->orWhere('slug', 'like', $prefix.'-c%');
                }
            })
            ->get();

        foreach ($jobs as $job) {
            $job->forceFill([
                'user_id' => $employer->customer_id,
                'company_name' => $employer->business_name,
                'company_description' => $employer->business_description,
                'company_website' => $employer->business_website,
                'company_logo' => $employer->business_logo,
                'logo_url' => $employer->business_logo,
                'company_industry' => 'Gaming and software',
                'contact_email' => $employer->business_email,
                'application_email' => $employer->business_email,
                'is_verified_employer' => true,
                'verified_employer' => 1,
                'is_active' => true,
                'status' => 'active',
                'posted_at' => now(),
                'expires_at' => now()->addYear(),
            ])->save();
        }

        $this->command?->info('Demo vacancies moved to '.$employer->business_name.': '.$jobs->count());
    }

    private function assignBusinesses(CustomerBusiness $mgnit, CustomerBusiness $gaming, CustomerBusiness $books): void
    {
        $gamingSlugs = ['entertainment', 'events', 'travel', 'resorts', 'sports-fitness', 'beauty', 'pets'];
        $bookSlugs = ['books', 'education', 'non-profit', 'donations'];

        $listings = CustomerBusiness::query()
            ->where(function ($q) {
                $q->whereBetween('id', [4, 34])->orWhereBetween('id', [51, 98]);
            })
            ->get();

        foreach ($listings as $listing) {
            $slug = (string) $listing->business_category_slug;
            $owner = $mgnit;
            if (in_array($slug, $gamingSlugs, true)) {
                $owner = $gaming;
            } elseif (in_array($slug, $bookSlugs, true) || stripos($listing->business_name, 'Education') !== false) {
                $owner = $books;
            }

            $listing->forceFill([
                'customer_id' => $owner->customer_id,
                'business_owner' => $owner->business_name,
                'status' => 'active',
            ])->save();
        }

        $this->command?->info('Demo business listings reassigned: '.$listings->count());
    }
}
