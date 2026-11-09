<?php

namespace Tests\Feature;

use App\Models\BannerAd;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Only banners that are paid and approved by us may show around the pages. */
class BannerPlacementTest extends TestCase
{
    use DatabaseTransactions;

    private function banner(array $extra = []): BannerAd
    {
        return BannerAd::forceCreate($extra + [
            'title' => 'Banner '.Str::random(5), 'slug' => 'banner-'.Str::random(10), 'business_name' => 'Test Co',
            'email' => 'test@example.test', 'banner_type' => 'image', 'banner_size' => '160x600',
            'banner_image' => 'banner-images/test.png', 'destination_link' => 'https://example.test',
            'banner_category_id' => \DB::table('banner_categories')->where('slug', 'vehicles')->value('id'),
            'country' => 'United Kingdom', 'promotion_tier' => 'standard', 'promotion_price' => 10,
            'status' => 'active', 'is_active' => true, 'approved_at' => now(), 'paid_at' => now(),
            'promotion_start' => now()->subDay(), 'promotion_end' => now()->addDays(10),
        ]);
    }

    private function ids(string $query): array
    {
        return collect($this->getJson('/api/v1/banner-ads/placements?'.$query)->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_only_paid_and_approved_banners_are_returned(): void
    {
        $good = $this->banner();
        $unpaid = $this->banner(['paid_at' => null]);
        $unapproved = $this->banner(['approved_at' => null]);
        $pending = $this->banner(['status' => 'pending', 'is_active' => false]);
        $expired = $this->banner(['promotion_end' => now()->subDays(3)]);

        $ids = $this->ids('position=side&limit=4');
        $this->assertContains($good->id, $ids);
        foreach ([$unpaid, $unapproved, $pending, $expired] as $bad) {
            $this->assertNotContains($bad->id, $ids);
        }
    }

    public function test_position_and_page_decide_which_banners_show(): void
    {
        $side = $this->banner();
        $strip = $this->banner(['banner_size' => '728x90']);

        $this->assertContains($side->id, $this->ids('position=side&limit=4'));
        $this->assertNotContains($strip->id, $this->ids('position=side&limit=4'));
        $this->assertContains($strip->id, $this->ids('position=top&limit=4'));

        // A vehicles banner is relevant on the vehicles page but not on the jobs page
        $this->assertContains($side->id, $this->ids('position=side&page=vehicles&limit=4'));
        $this->assertNotContains($side->id, $this->ids('position=side&page=jobs&limit=4'));
    }

    public function test_banner_prices_are_the_paid_plans_with_no_free_option(): void
    {
        $options = collect($this->getJson('/api/v1/banner-ads/promotion-options')->assertOk()->json('data'));

        $this->assertEquals(['standard' => 10.0, 'featured' => 20.0, 'promoted' => 25.0, 'sponsored' => 30.0], $options->pluck('price', 'tier')->map(fn ($p) => (float) $p)->all());
        $this->assertTrue($options->every(fn ($o) => $o['price'] >= 10 && (int) $o['duration'] === 15));
    }
}
