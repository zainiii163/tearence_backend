<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\DashboardPerformanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Dashboard performance snapshot (Clive, Oct 2026): live rings from real adverts,
 * "Mark as sold" feeding Sales, and real day-by-day weekly views.
 */
class DashboardPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Sam',
            'last_name' => 'Seller',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
    }

    private function advert(Customer $owner, array $attrs = []): string
    {
        $id = (string) Str::uuid();
        DB::table('buysell_adverts')->insert(array_merge([
            'id' => $id,
            'user_id' => $owner->customer_id,
            'title' => 'Leather bag',
            'description' => 'Brown leather bag',
            'category_id' => (string) Str::uuid(),
            'condition' => 'good',
            'price' => 10,
            'currency' => 'GBP',
            'country' => 'United Kingdom',
            'seller_name' => 'Sam',
            'seller_email' => 'sam@example.test',
            'images' => '[]',
            'status' => 'active',
            'views_count' => 40,
            'saves_count' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        return $id;
    }

    private function auth(Customer $c): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    public function test_rings_come_from_the_customers_real_adverts(): void
    {
        $owner = $this->customer();
        $this->advert($owner);
        $this->advert($owner, ['status' => 'paused', 'views_count' => 60, 'saves_count' => 6]);

        $rings = $this->getJson('/api/v1/dashboard/performance', $this->auth($owner))
            ->assertOk()
            ->json('data.rings');

        $this->assertSame(50, $rings['active_ads']['percent']);           // 1 of 2 live
        $this->assertSame(10, $rings['engagement']['percent']);           // 10 saves / 100 views
        $this->assertSame('Sales', $rings['sales']['label']);
        $this->assertSame(0, $rings['sales']['detail']['count']);
        $this->assertSame(0, $rings['alerts']['percent']);                // no notifications yet
        $this->assertSame('No alerts yet', $rings['alerts']['label']);
    }

    public function test_marking_a_bag_sold_for_ten_pounds_shows_in_sales(): void
    {
        $owner = $this->customer();
        $id = $this->advert($owner);

        $this->postJson("/api/v1/dashboard/adverts/buy-sell/{$id}/sold", ['price' => 10], $this->auth($owner))
            ->assertOk();

        $sales = $this->getJson('/api/v1/dashboard/performance', $this->auth($owner))->json('data.rings.sales');
        $this->assertSame('£10', $sales['display']);
        $this->assertSame(1, $sales['detail']['count']);
        $this->assertSame('Leather bag', $sales['detail']['items'][0]['title']);
        $this->assertSame(100, $sales['percent']);                        // its only item, now sold
        $this->assertSame('paused', DB::table('buysell_adverts')->where('id', $id)->value('status'));

        $this->deleteJson("/api/v1/dashboard/adverts/buy-sell/{$id}/sold", [], $this->auth($owner))->assertOk();
        $this->assertSame(0, $this->getJson('/api/v1/dashboard/performance', $this->auth($owner))->json('data.rings.sales.detail.count'));
        $this->assertSame('active', DB::table('buysell_adverts')->where('id', $id)->value('status'));
    }

    public function test_cannot_mark_someone_elses_advert_sold(): void
    {
        $id = $this->advert($this->customer());

        $this->postJson("/api/v1/dashboard/adverts/buy-sell/{$id}/sold", ['price' => 10], $this->auth($this->customer()))
            ->assertNotFound();
        $this->assertSame(0, DB::table('advert_sales')->where('advert_id', $id)->count());
    }

    public function test_jobs_cannot_be_marked_sold(): void
    {
        $this->postJson('/api/v1/dashboard/adverts/jobs/1/sold', ['price' => 10], $this->auth($this->customer()))
            ->assertStatus(422);
    }

    public function test_weekly_views_are_daily_differences_of_snapshots(): void
    {
        $owner = $this->customer();
        $today = CarbonImmutable::parse('2026-10-24');
        foreach (['2026-10-21' => 100, '2026-10-22' => 107, '2026-10-24' => 125] as $date => $views) {
            DB::table('dashboard_daily_stats')->insert([
                'customer_id' => $owner->customer_id, 'date' => $date, 'views' => $views,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $week = app(DashboardPerformanceService::class)->forCustomer($owner)->weeklyViews($today);
        $byDate = collect($week['days'])->pluck('views', 'date');

        $this->assertNull($byDate['2026-10-21']);   // first snapshot, nothing to compare
        $this->assertSame(7, $byDate['2026-10-22']);
        $this->assertNull($byDate['2026-10-23']);   // no snapshot that day
        $this->assertSame(18, $byDate['2026-10-24']);
        $this->assertSame('2026-10-21', $week['tracking_since']);
    }

    public function test_shares_likes_enquiries_and_sales_head_the_dashboard(): void
    {
        $owner = $this->customer();
        $bag = $this->advert($owner);
        $this->advert($owner, ['title' => 'Old lamp', 'views_count' => 5, 'saves_count' => 0]);

        // Guests share the bag twice
        $this->postJson("/api/v1/adverts/buy-sell/{$bag}/share", ['channel' => 'whatsapp'])->assertOk();
        $this->postJson("/api/v1/adverts/buy-sell/{$bag}/share")->assertOk();
        $this->postJson("/api/v1/dashboard/adverts/buy-sell/{$bag}/sold", ['price' => 10], $this->auth($owner))->assertOk();

        $adverts = $this->getJson('/api/v1/dashboard/performance', $this->auth($owner))->json('data.adverts');

        $this->assertSame(2, $adverts['totals']['adverts']);
        $this->assertSame(4, $adverts['totals']['likes']);
        $this->assertSame(2, $adverts['totals']['shares']);
        $this->assertSame(1, $adverts['totals']['sales']);
        $this->assertSame('£10', $adverts['totals']['sales_display']);

        $top = $adverts['items'][0];
        $this->assertSame('Leather bag', $top['title']);
        $this->assertSame(2, $top['shares']);
        $this->assertSame(4, $top['likes']);
        $this->assertSame(10.0, (float) $top['sold']['price']);
    }

    public function test_sharing_an_unknown_advert_is_refused(): void
    {
        $this->postJson('/api/v1/adverts/buy-sell/'.Str::uuid().'/share')->assertNotFound();
        $this->postJson('/api/v1/adverts/not-a-type/1/share')->assertNotFound();
    }
}
