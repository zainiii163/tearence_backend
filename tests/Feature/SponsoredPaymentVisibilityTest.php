<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\SponsoredAdvert;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** The paid Sponsored page only shows adverts that have been paid for. */
class SponsoredPaymentVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    private function advert(array $extra = []): SponsoredAdvert
    {
        return SponsoredAdvert::forceCreate($extra + [
            'title' => 'Advert '.Str::random(6), 'slug' => 'advert-'.Str::random(10), 'description' => 'A sponsored advert for testing',
            'advert_type' => 'product', 'country' => 'United Kingdom', 'city' => 'London', 'seller_name' => 'Seller',
            'phone' => '0123456789', 'email' => 'seller@example.test', 'sponsorship_price' => 10,
            'is_active' => true, 'payment_status' => 'paid', 'sponsorship_tier' => 'basic',
        ]);
    }

    public function test_unpaid_adverts_do_not_show_even_if_marked_active(): void
    {
        $paid = $this->advert();
        $unpaid = $this->advert(['payment_status' => 'pending']);

        $ids = SponsoredAdvert::active()->pluck(SponsoredAdvert::query()->getModel()->getKeyName())->all();
        $this->assertContains($paid->getKey(), $ids);
        $this->assertNotContains($unpaid->getKey(), $ids);
    }

    public function test_a_member_cannot_switch_an_unpaid_advert_on_from_an_edit(): void
    {
        $owner = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Spon', 'last_name' => 'Sor', 'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'), 'email_verified_at' => now(),
        ]);
        $unpaid = $this->advert(['payment_status' => 'pending', 'is_active' => false, 'created_by' => $owner->customer_id]);
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        $response = $this->putJson('/api/v1/sponsored-adverts/'.$unpaid->getKey(), ['title' => 'New title here', 'is_active' => true, 'payment_status' => 'paid'], ['Authorization' => 'Bearer '.JWTAuth::fromUser($owner)]);

        $this->assertNotContains($response->status(), [404, 405], 'the edit route must exist for this check to mean anything');
        $fresh = $unpaid->fresh();
        $this->assertSame('pending', $fresh->payment_status);
        $this->assertFalse((bool) $fresh->is_active);
    }
}
