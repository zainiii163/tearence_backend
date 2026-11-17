<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** The property business dashboard reports sales, lettings, enquiries and views. */
class PropertyDashboardStatsTest extends TestCase
{
    use DatabaseTransactions;

    private function property(int $owner, string $category, string $status, float $price, int $views, int $enquiries): void
    {
        DB::table('properties')->insert([
            'user_id' => $owner, 'title' => 'Flat '.Str::random(4), 'category' => $category,
            'property_type' => 'residential', 'country' => 'UK', 'city' => 'Leeds', 'price' => $price,
            'cover_image' => 'x.jpg', 'seller_name' => 'Ada', 'seller_phone' => '1', 'seller_email' => 'a@b.test',
            'slug' => Str::random(12), 'sale_status' => $status, 'active' => 1, 'approved' => 1, 'views' => $views,
            'enquiries' => $enquiries, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_property_dashboard_stats(): void
    {
        $c = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Agent',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
        $this->property($c->customer_id, 'buy', 'available', 200000, 10, 2);
        $this->property($c->customer_id, 'buy', 'sold', 150000, 5, 1);
        $this->property($c->customer_id, 'rent', 'available', 900, 7, 3);
        $this->property($c->customer_id, 'rent', 'let', 800, 1, 0);

        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();
        $res = $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($c)])
            ->getJson('/api/v1/business/dashboard-stats?category=property');

        $res->assertOk()
            ->assertJsonPath('data.property.total', 4)
            ->assertJsonPath('data.property.for_sale', 1)
            ->assertJsonPath('data.property.to_rent', 1)
            ->assertJsonPath('data.property.sold', 1)
            ->assertJsonPath('data.property.let', 1)
            ->assertJsonPath('data.property.enquiries', 6)
            ->assertJsonPath('data.property.views', 23)
            ->assertJsonPath('data.stats.listings', 4);

        $bizId = DB::table('customer_business')->insertGetId([
            'customer_id' => $c->customer_id, 'slug' => 'agent-'.Str::random(5), 'business_name' => 'Agent Ltd',
            'business_phone_number' => '1', 'business_address' => 'x', 'business_email' => 'a@agent.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $public = $this->getJson('/api/v1/business/'.$bizId.'/properties');
        $public->assertOk();
        $this->assertCount(4, $public->json('data.items'));
    }
}
