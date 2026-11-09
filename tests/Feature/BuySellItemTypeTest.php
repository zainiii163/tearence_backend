<?php

namespace Tests\Feature;

use App\Models\BuySellAdvert;
use App\Models\BuySellCategory;
use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Buy & Sell adverts can be for sale, for swap or a give away. */
class BuySellItemTypeTest extends TestCase
{
    use DatabaseTransactions;

    private function postAdvert(array $extra): \Illuminate\Testing\TestResponse
    {
        $user = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Swap', 'last_name' => 'Seller',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'), 'email_verified_at' => now(),
        ]);
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        $base = [
            'title' => 'Old guitar', 'description' => 'A well loved acoustic guitar for the right person',
            'category_id' => BuySellCategory::query()->value('id'), 'condition' => 'good', 'price' => 0, 'currency' => 'USD',
            'country' => 'United Kingdom', 'city' => 'London', 'seller_name' => 'Swap Seller', 'seller_email' => 'seller@example.test',
            'preferred_contact' => 'email',
        ];

        return $this->postJson('/api/v1/buysell', $base + $extra, ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)]);
    }

    public function test_swap_advert_saves_what_the_member_wants_in_exchange(): void
    {
        $this->postAdvert(['item_type' => 'for_swap', 'swap_for' => 'A bicycle'])->assertStatus(201);

        $advert = BuySellAdvert::where('title', 'Old guitar')->latest('created_at')->firstOrFail();
        $this->assertSame('for_swap', $advert->item_type);
        $this->assertSame('A bicycle', $advert->swap_for);
    }

    public function test_give_away_is_saved_and_defaults_to_for_sale_when_missing(): void
    {
        $this->postAdvert(['item_type' => 'give_away'])->assertStatus(201);
        $this->assertSame('give_away', BuySellAdvert::where('title', 'Old guitar')->latest('created_at')->firstOrFail()->item_type);

        $this->postAdvert(['price' => 25])->assertStatus(201);
        $this->assertSame('for_sale', BuySellAdvert::where('title', 'Old guitar')->latest('created_at')->firstOrFail()->item_type);
    }

    public function test_unknown_item_type_is_rejected(): void
    {
        $this->postAdvert(['item_type' => 'auction'])->assertStatus(422);
    }
}
