<?php

namespace App\Services;

use App\Models\AdPricingPlan;
use App\Models\PromoPricingPlan;
use App\Models\SponsoredPricingPlan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AdvertiserPackageRecommendationService
{
    /**
     * Catalog of WWA advertising products for the AI agent + deterministic picks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalog(): array
    {
        $items = [];

        if (Schema::hasTable('promo_pricing_plans')) {
            PromoPricingPlan::query()
                ->active()
                ->orderBy('sort_order')
                ->orderBy('price_usd')
                ->limit(40)
                ->get()
                ->each(function (PromoPricingPlan $plan) use (&$items) {
                    $items[] = [
                        'slug' => 'promo-' . ($plan->slug ?: $plan->id),
                        'name' => $plan->name,
                        'type' => 'promo',
                        'vertical' => $plan->vertical ?? 'all',
                        'tier' => $plan->tier,
                        'price_usd' => (float) $plan->price_usd,
                        'duration_days' => (int) $plan->duration_days,
                        'description' => $plan->description,
                        'features' => $plan->features ?? [],
                        'cta_url' => $this->ctaForVertical($plan->vertical),
                        'is_popular' => (bool) $plan->is_popular,
                    ];
                });
        }

        if (Schema::hasTable('ad_pricing_plans')) {
            AdPricingPlan::query()
                ->active()
                ->orderBy('sort_order')
                ->orderBy('price')
                ->limit(30)
                ->get()
                ->each(function (AdPricingPlan $plan) use (&$items) {
                    $type = strtolower((string) $plan->ad_type);
                    $items[] = [
                        'slug' => 'ad-' . $type . '-' . $plan->id,
                        'name' => $plan->name,
                        'type' => $type ?: 'ad',
                        'vertical' => 'all',
                        'tier' => $plan->is_featured ? 'featured' : 'standard',
                        'price_usd' => (float) $plan->price,
                        'duration_days' => (int) $plan->duration_days,
                        'description' => $plan->description,
                        'features' => $plan->features ?? [],
                        'cta_url' => $this->ctaForAdType($type),
                        'is_popular' => (bool) $plan->is_featured,
                    ];
                });
        }

        if (Schema::hasTable('sponsored_pricing_plans')) {
            try {
                SponsoredPricingPlan::query()
                    ->active()
                    ->orderBy('sort_order')
                    ->limit(20)
                    ->get()
                    ->each(function (SponsoredPricingPlan $plan) use (&$items) {
                        $items[] = [
                            'slug' => 'sponsored-' . ($plan->slug ?: $plan->plan_id),
                            'name' => $plan->name ?? 'Sponsored listing',
                            'type' => 'sponsored',
                            'vertical' => 'all',
                            'tier' => $plan->tier ?? 'sponsored',
                            'price_usd' => (float) ($plan->price ?? 0),
                            'duration_days' => (int) ($plan->duration_days ?? 30),
                            'description' => $plan->description ?? 'Sponsored placement across WWA',
                            'features' => is_array($plan->features ?? null) ? $plan->features : [],
                            'cta_url' => '/sponsored-adverts',
                            'is_popular' => (bool) ($plan->is_featured ?? false),
                        ];
                    });
            } catch (\Throwable $e) {
                // Table shape may vary — skip silently
            }
        }

        // Always include static fallbacks so recommendations work even with empty DB
        if (empty($items)) {
            $items = $this->fallbackCatalog();
        }

        return $items;
    }

    /**
     * Pick 1–3 packages from catalog based on budget + goals + category.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<int, string>|null  $preferredSlugs
     * @return array<int, array<string, mixed>>
     */
    public function recommend(array $fields, ?array $preferredSlugs = null): array
    {
        $catalog = collect($this->catalog());
        $budgetMax = $this->budgetMaxUsd($fields['budget_band'] ?? null);
        $industry = strtolower((string) ($fields['industry'] ?? ''));
        $goals = strtolower((string) ($fields['goals'] ?? ''));

        $scored = $catalog->map(function (array $item) use ($budgetMax, $industry, $goals, $preferredSlugs) {
            $score = 0;
            $price = (float) ($item['price_usd'] ?? 0);

            if ($budgetMax !== null) {
                if ($price <= $budgetMax) {
                    $score += 40;
                    // Prefer packages near budget (not rock-bottom only)
                    if ($budgetMax > 0 && $price >= $budgetMax * 0.35) {
                        $score += 10;
                    }
                } else {
                    $score -= 30;
                }
            } else {
                $score += 10;
            }

            $vertical = strtolower((string) ($item['vertical'] ?? 'all'));
            if ($industry && ($vertical === 'all' || str_contains($industry, $vertical) || str_contains($vertical, $industry))) {
                $score += 20;
            }

            $type = strtolower((string) ($item['type'] ?? ''));
            if (str_contains($goals, 'brand') && in_array($type, ['sponsored', 'banner', 'featured'], true)) {
                $score += 15;
            }
            if (str_contains($goals, 'lead') && in_array($type, ['promo', 'promoted', 'featured'], true)) {
                $score += 15;
            }
            if (str_contains($goals, 'hire') || str_contains($goals, 'job')) {
                if ($vertical === 'jobs' || str_contains($type, 'job')) {
                    $score += 25;
                }
            }

            if (! empty($item['is_popular'])) {
                $score += 8;
            }

            if ($preferredSlugs && in_array($item['slug'], $preferredSlugs, true)) {
                $score += 50;
            }

            $item['_score'] = $score;

            return $item;
        });

        return $scored
            ->sortByDesc('_score')
            ->take(3)
            ->values()
            ->map(function (array $item) {
                unset($item['_score']);

                return $item;
            })
            ->all();
    }

    public function catalogSummaryForPrompt(): string
    {
        return collect($this->catalog())
            ->take(25)
            ->map(function (array $item) {
                $price = number_format((float) $item['price_usd'], 0);
                $days = (int) ($item['duration_days'] ?? 0);

                return sprintf(
                    '- %s (%s): $%s / %sd — %s [slug:%s]',
                    $item['name'],
                    $item['type'],
                    $price,
                    $days,
                    Str::limit((string) ($item['description'] ?? ''), 80),
                    $item['slug']
                );
            })
            ->implode("\n");
    }

    protected function budgetMaxUsd(?string $band): ?float
    {
        if (! $band) {
            return null;
        }
        $band = strtolower($band);
        if (preg_match('/(\d+)\s*-\s*(\d+)/', $band, $m)) {
            return (float) $m[2];
        }
        if (preg_match('/under\s*\$?(\d+)/', $band, $m) || preg_match('/<\s*\$?(\d+)/', $band, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/\$?(\d+)\+/', $band, $m) || preg_match('/over\s*\$?(\d+)/', $band, $m)) {
            return (float) $m[1] * 3; // soft upper for matching
        }
        if (in_array($band, ['low', 'starter', 'free', 'budget'], true)) {
            return 50.0;
        }
        if (in_array($band, ['medium', 'mid', 'standard'], true)) {
            return 200.0;
        }
        if (in_array($band, ['high', 'premium', 'enterprise'], true)) {
            return 2000.0;
        }

        return null;
    }

    protected function ctaForVertical(?string $vertical): string
    {
        return match (strtolower((string) $vertical)) {
            'property' => '/property',
            'buysell', 'buy-sell' => '/buy-sell',
            'services' => '/services',
            'jobs' => '/jobs',
            'events' => '/events-venues',
            'vehicles' => '/vehicles',
            'books' => '/books',
            'funding' => '/funding',
            'banners' => '/banners',
            'resorts' => '/resorts-travel',
            'images' => '/images',
            'affiliates' => '/affiliates',
            default => '/adverts/calculators',
        };
    }

    protected function ctaForAdType(string $type): string
    {
        return match (true) {
            str_contains($type, 'featured') => '/featured-adverts',
            str_contains($type, 'promoted') => '/promoted-adverts',
            str_contains($type, 'sponsored') => '/sponsored-adverts',
            str_contains($type, 'banner') => '/banners',
            default => '/adverts/calculators',
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function fallbackCatalog(): array
    {
        return [
            [
                'slug' => 'promo-starter',
                'name' => 'Starter Promo Listing',
                'type' => 'promo',
                'vertical' => 'all',
                'tier' => 'starter',
                'price_usd' => 0,
                'duration_days' => 14,
                'description' => 'Free starter listing to test Worldwide Adverts reach.',
                'features' => ['Basic visibility', 'Category listing'],
                'cta_url' => '/register?type=business',
                'is_popular' => true,
            ],
            [
                'slug' => 'ad-featured-30',
                'name' => 'Featured Advert — 30 days',
                'type' => 'featured',
                'vertical' => 'all',
                'tier' => 'featured',
                'price_usd' => 49,
                'duration_days' => 30,
                'description' => 'Homepage and category featured placement.',
                'features' => ['Featured badge', 'Priority ranking'],
                'cta_url' => '/featured-adverts',
                'is_popular' => true,
            ],
            [
                'slug' => 'ad-promoted-30',
                'name' => 'Promoted Advert — 30 days',
                'type' => 'promoted',
                'vertical' => 'all',
                'tier' => 'promoted',
                'price_usd' => 99,
                'duration_days' => 30,
                'description' => 'Promoted slots across high-traffic marketplace hubs.',
                'features' => ['Multi-hub placement', 'Analytics'],
                'cta_url' => '/promoted-adverts',
                'is_popular' => false,
            ],
            [
                'slug' => 'ad-sponsored-30',
                'name' => 'Sponsored Campaign — 30 days',
                'type' => 'sponsored',
                'vertical' => 'all',
                'tier' => 'sponsored',
                'price_usd' => 199,
                'duration_days' => 30,
                'description' => 'Premium sponsored placement for brand awareness.',
                'features' => ['Premium placement', 'Sales support'],
                'cta_url' => '/sponsored-adverts',
                'is_popular' => false,
            ],
            [
                'slug' => 'banner-leaderboard',
                'name' => 'Banner Ads — Leaderboard',
                'type' => 'banner',
                'vertical' => 'banners',
                'tier' => 'banner',
                'price_usd' => 149,
                'duration_days' => 30,
                'description' => 'Site-wide banner inventory for brand campaigns.',
                'features' => ['Leaderboard size', 'Geo targeting options'],
                'cta_url' => '/banners',
                'is_popular' => false,
            ],
        ];
    }
}
