<?php

namespace App\Services;

use App\Helpers\CommunityAuthHelper;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a business sees first on its dashboard, in the words of its own category:
 * tiles (live, sold, enquiries...), money cards and its latest adverts.
 *
 * Built on the advert inventory, so it uses the same owner and status rules as "My adverts".
 * Property has its own richer view (BusinessDashboardStatsService::propertyInsights).
 */
class CategoryOverviewService
{
    /**
     * tile = [label, hint, metric]. Metrics: active, expiring_soon, paused, expired, sold, pending, total,
     * attention (paused + expired + pending), views, saves, enquiries, clicks, shares, or "stat:<key>" from the dashboard stats.
     */
    private const CONFIG = [
        'buy-sell' => [
            'noun' => 'items', 'types' => ['buy-sell'], 'tab' => 'buy-sell',
            'tiles' => [
                ['Items for sale', 'Live now', 'active'], ['Sold', 'Marked as sold', 'sold'],
                ['Item views', 'All items', 'views'], ['Saves', 'Added to favourites', 'saves'],
                ['Expiring soon', 'Within 7 days', 'expiring_soon'], ['Needs attention', 'Paused, expired or unpaid', 'attention'],
            ],
        ],
        'business' => [
            'noun' => 'listings', 'types' => [], 'tab' => 'business',
            'tiles' => [
                ['Company listings', 'Directory presence', 'stat:listings'], ['Business leads', 'Contact requests', 'stat:leads'],
                ['Profile views', 'Last 30 days', 'stat:views'], ['Affiliate offers', 'Products to promote', 'stat:offers'],
            ],
        ],
        'services' => [
            'noun' => 'services', 'types' => ['services'], 'tab' => 'services',
            'tiles' => [
                ['Live services', 'Gigs and packages', 'active'], ['Enquiries', 'Clients asking', 'enquiries'],
                ['Service views', 'All services', 'views'], ['Paused', 'Switched off', 'paused'],
                ['Expiring soon', 'Within 7 days', 'expiring_soon'], ['Sold / booked', 'Marked complete', 'sold'],
            ],
        ],
        'jobs' => [
            'noun' => 'vacancies', 'types' => ['jobs'], 'tab' => 'jobs',
            'tiles' => [
                ['Open roles', 'Live vacancies', 'active'], ['Applications', 'Candidates applied', 'enquiries'],
                ['Job views', 'All vacancies', 'views'], ['Closed / paused', 'Not taking applications', 'paused'],
                ['Expiring soon', 'Within 7 days', 'expiring_soon'], ['Expired', 'Repost to reopen', 'expired'],
            ],
        ],
        'software' => [
            'noun' => 'products', 'types' => ['templates'], 'tab' => 'templates',
            'tiles' => [
                ['Products listed', 'Scripts, themes and apps', 'total'], ['Product views', 'All products', 'views'],
                ['Affiliate offers', 'Promoters selling for you', 'stat:offers'], ['Pending review', 'Awaiting approval', 'pending'],
            ],
        ],
        'events' => [
            'noun' => 'events and venues', 'types' => ['events-venues'], 'tab' => 'events-venues',
            'tiles' => [
                ['Live events and venues', 'Visible now', 'active'], ['Enquiries', 'Ticket and booking interest', 'enquiries'],
                ['Page views', 'All events', 'views'], ['Saves', 'Added to favourites', 'saves'],
                ['Expiring soon', 'Within 7 days', 'expiring_soon'], ['Ended', 'Past events', 'expired'],
            ],
        ],
        'adverts' => [
            'noun' => 'campaigns', 'types' => ['sponsored', 'featured', 'promoted', 'banners'], 'tab' => 'sponsored',
            'tiles' => [
                ['Active campaigns', 'Sponsored, featured, promoted, banners', 'active'], ['Impressions', 'Views of your adverts', 'views'],
                ['Clicks', 'Taps through', 'clicks'], ['Expiring soon', 'Within 7 days', 'expiring_soon'],
                ['Awaiting payment', 'Not live until paid', 'pending'], ['Expired', 'Repost to run again', 'expired'],
            ],
        ],
        'funding' => [
            'noun' => 'projects', 'types' => ['funding'], 'tab' => 'funding',
            'tiles' => [
                ['Live projects', 'Open to backers', 'active'], ['Project views', 'All projects', 'views'],
                ['Pending review', 'Awaiting approval', 'pending'], ['Ended', 'Past deadline', 'expired'],
            ],
        ],
        'stores' => [
            'noun' => 'products', 'types' => [], 'tab' => 'store',
            'tiles' => [
                ['Store products', 'Catalogue size', 'stat:listings'], ['Store visits', 'Last 30 days', 'stat:views'],
                ['Affiliate offers', 'Promoters selling for you', 'stat:offers'],
            ],
        ],
        'books' => [
            'noun' => 'books', 'types' => ['books'], 'tab' => 'books',
            'tiles' => [
                ['Books live', 'On sale now', 'active'], ['Sold', 'Marked as sold', 'sold'],
                ['Book views', 'All titles', 'views'], ['Saves', 'Added to favourites', 'saves'],
                ['Expiring soon', 'Within 7 days', 'expiring_soon'], ['Needs attention', 'Paused, expired or unpaid', 'attention'],
            ],
        ],
        'vehicles' => [
            'noun' => 'vehicles', 'types' => ['vehicles'], 'tab' => 'vehicles',
            'tiles' => [
                ['In stock', 'Live adverts', 'active'], ['Sold', 'Marked as sold', 'sold'],
                ['Enquiries', 'Buyer interest', 'enquiries'], ['Advert views', 'All vehicles', 'views'],
                ['Clicks', 'Phone and listing taps', 'clicks'], ['Expiring soon', 'Within 7 days', 'expiring_soon'],
            ],
        ],
        'donations' => [
            'noun' => 'causes', 'types' => ['donations'], 'tab' => 'donations',
            'tiles' => [
                ['Active causes', 'Taking donations', 'active'], ['Cause views', 'All campaigns', 'views'],
                ['Pending review', 'Awaiting approval', 'pending'], ['Ended', 'Past deadline', 'expired'],
            ],
        ],
        'images' => [
            'noun' => 'images', 'types' => ['images'], 'tab' => 'commerce',
            'manage_path' => '/dashboard?tab=commerce&sub=sales&mode=selling',
            'tiles' => [
                ['Media assets', 'Images and clips', 'stat:listings'], ['Asset views', 'All assets', 'stat:views'],
                ['Downloads', 'Licences sold or downloaded', 'stat:downloads'], ['Saves', 'Added to favourites', 'stat:saves'],
            ],
        ],
        'classifieds' => [
            'noun' => 'classified ads', 'types' => ['ads'], 'tab' => 'ads',
            'tiles' => [
                ['Classifieds live', 'Active ads', 'active'], ['Expiring soon', 'Within 7 days', 'expiring_soon'],
                ['Expired', 'Repost to run again', 'expired'], ['Paused', 'Switched off', 'paused'],
            ],
        ],
        'affiliate' => [
            'noun' => 'offers', 'types' => [], 'tab' => 'affiliates',
            'tiles' => [
                ['Your offers', 'Products to promote', 'stat:offers'], ['Pending promoters', 'Awaiting approval', 'stat:applicants'],
                ['Hop clicks', 'Tracked traffic', 'stat:hops'], ['Sales via promoters', 'Bought with hop links', 'stat:sales'],
                ['Offer views', 'All offers', 'stat:views'], ['Promoter applications', 'All time', 'stat:applications'],
            ],
        ],
        'resorts' => [
            'noun' => 'listings', 'types' => ['resorts-travel'], 'tab' => 'resorts-travel',
            'tiles' => [
                ['Travel listings', 'Live now', 'active'], ['Paused', 'Switched off', 'paused'],
                ['Expiring soon', 'Within 7 days', 'expiring_soon'], ['Expired', 'Repost to reopen', 'expired'],
            ],
        ],
        'investment' => [
            'noun' => 'opportunities', 'types' => ['sponsored'], 'tab' => 'sponsored',
            'tiles' => [
                ['Opportunities live', 'Businesses for sale', 'stat:listings'], ['Investor interest', 'Enquiries', 'stat:enquiries'],
                ['Deck views', 'Last 30 days', 'stat:views'],
            ],
        ],
    ];

    public static function supports(string $category): bool
    {
        return isset(self::CONFIG[$category]);
    }

    public function build(string $category, ?Customer $customer, array $stats = []): ?array
    {
        $config = self::CONFIG[$category] ?? null;
        if (! $config || ! $customer) {
            return null;
        }

        try {
            if ($category === 'images') {
                $stats = array_merge($stats, $this->imageStats($customer));
            }
            $rows = collect();
            if ($config['types']) {
                $rows = app(UserAdvertInventoryService::class)->forCustomer($customer)->all()
                    ->whereIn('type', $config['types'])->values();
            }
            if ($category === 'investment') {
                $rows = $rows->where('advert_type', 'business')->values();
                $stats['listings'] = $rows->where('state', 'active')->count();
                $stats['views'] = (int) $rows->sum(fn ($row) => $row['stats']['views'] ?? 0);
            }
            $summary = $rows->isNotEmpty() ? app(UserAdvertInventoryService::class)->summary($rows) : [];

            $tiles = [];
            foreach ($config['tiles'] as [$label, $hint, $metric]) {
                $tiles[] = [
                    'label' => $label,
                    'hint' => $hint,
                    'value' => $this->metric($metric, $summary, $stats),
                ];
            }

            return [
                'category' => $category,
                'noun' => $config['noun'],
                'manage_path' => $config['manage_path'] ?? '/dashboard?tab='.$config['tab'],
                'tiles' => $tiles,
                'money' => $this->money($category, $customer, $stats),
                'rows' => $rows->sortByDesc(fn ($r) => (string) ($r['created_at'] ?? ''))->take(6)->map(fn ($r) => [
                    'id' => $r['id'],
                    'title' => $r['title'],
                    'type_label' => $r['type_label'],
                    'state' => $r['state'],
                    'expires_at' => $r['expires_at'],
                    'days_left' => $r['days_left'],
                    'views' => (int) ($r['stats']['views'] ?? 0),
                    'enquiries' => (int) (($r['stats']['enquiries'] ?? 0) + ($r['stats']['applications'] ?? 0)),
                    'price' => $r['price'],
                    'currency' => $r['currency'],
                    'view_path' => $r['view_path'],
                ])->values()->all(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function metric(string $metric, array $summary, array $stats): int
    {
        if (str_starts_with($metric, 'stat:')) {
            return (int) ($stats[substr($metric, 5)] ?? 0);
        }

        return match ($metric) {
            'attention' => (int) (($summary['paused'] ?? 0) + ($summary['expired'] ?? 0) + ($summary['pending'] ?? 0)),
            default => (int) ($summary[$metric] ?? 0),
        };
    }

    /** Money cards for the categories that handle money (funding, donations, stores, affiliates). */
    private function money(string $category, Customer $customer, array $stats): array
    {
        $cid = (int) $customer->customer_id;
        $money = [];

        if ($category === 'funding' && Schema::hasTable('funding_projects') && Schema::hasColumn('funding_projects', 'customer_id')) {
            $q = DB::table('funding_projects')->where('customer_id', $cid);
            $raised = (float) (clone $q)->sum('current_funded');
            $goal = (float) (clone $q)->sum('funding_goal');
            $money[] = ['label' => 'Raised so far', 'value' => $raised, 'format' => 'money', 'hint' => $goal > 0 ? round($raised / $goal * 100).'% of your goals' : 'Across your projects'];
            $money[] = ['label' => 'Funding goals', 'value' => $goal, 'format' => 'money', 'hint' => 'Total you are aiming for'];
            $money[] = ['label' => 'Backers', 'value' => (int) (clone $q)->sum('backers_count'), 'format' => 'number', 'hint' => 'People who pledged'];
        }

        if ($category === 'donations' && Schema::hasTable('donations')) {
            $uid = CommunityAuthHelper::usersUserId($customer, false);
            $owner = Schema::hasColumn('donations', 'user_id') ? ($cid ?: $uid) : null;
            if ($owner) {
                $q = DB::table('donations')->where('user_id', $owner);
                $raised = (float) (clone $q)->sum('current_amount');
                $goal = (float) (clone $q)->sum('goal_amount');
                $money[] = ['label' => 'Raised so far', 'value' => $raised, 'format' => 'money', 'hint' => $goal > 0 ? round($raised / $goal * 100).'% of your goals' : 'Across your causes'];
                $money[] = ['label' => 'Fundraising goals', 'value' => $goal, 'format' => 'money', 'hint' => 'Total you are aiming for'];
                $money[] = ['label' => 'Donors', 'value' => (int) (clone $q)->sum('donor_count'), 'format' => 'number', 'hint' => 'People who gave'];
            }
        }

        if ($category === 'stores' && Schema::hasTable('store_orders') && Schema::hasColumn('store_orders', 'seller_id')) {
            $q = DB::table('store_orders')->where('seller_id', $cid)->where('payment_status', '!=', 'failed');
            $money[] = ['label' => 'Store orders', 'value' => (int) (clone $q)->count(), 'format' => 'number', 'hint' => 'Paid and pending'];
            $money[] = ['label' => 'Store revenue', 'value' => (float) (clone $q)->sum('seller_amount'), 'format' => 'money', 'hint' => 'After platform fees'];
        }

        if ($category === 'affiliate') {
            $money[] = ['label' => 'Sales volume', 'value' => (float) ($stats['affiliate_sales_volume'] ?? 0), 'format' => 'money', 'hint' => 'Sold through promoters'];
            $money[] = ['label' => 'Commissions owed', 'value' => (float) ($stats['affiliate_commissions_owed'] ?? 0), 'format' => 'money', 'hint' => 'You pay the % you offered'];
        }

        return $money;
    }

    /** Stock images are owned by the authenticated customer, matching ImagesAdvertController. */
    private function imageStats(Customer $customer): array
    {
        $rows = app(UserAdvertInventoryService::class)->forCustomer($customer)->all()->where('type', 'images');

        return [
            'listings' => $rows->count(),
            'views' => (int) $rows->sum(fn ($row) => $row['stats']['views'] ?? 0),
            'downloads' => (int) $rows->sum(fn ($row) => $row['stats']['downloads'] ?? 0),
            'saves' => (int) $rows->sum(fn ($row) => $row['stats']['saves'] ?? 0),
        ];
    }
}
