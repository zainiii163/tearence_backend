<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class BoostPricingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_listing_plans_use_the_boost_prices_for_15_days(): void
    {
        $plans = collect($this->getJson('/api/v1/promo/pricing-plans?listingTiersOnly=1')->assertOk()->json('data'));

        $expected = ['paid' => 10.0, 'featured' => 20.0, 'promoted' => 25.0, 'sponsored' => 30.0];
        foreach ($expected as $tier => $price) {
            $plan = $plans->firstWhere('tier', $tier);
            $this->assertNotNull($plan, "missing tier $tier");
            $this->assertEquals($price, (float) $plan['price_usd'], "price for $tier");
            $this->assertSame(15, (int) $plan['duration_days'], "days for $tier");
        }
        $this->assertSame('Boost', $plans->firstWhere('tier', 'paid')['name']);
    }
}
