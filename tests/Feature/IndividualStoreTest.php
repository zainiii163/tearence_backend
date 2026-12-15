<?php

namespace Tests\Feature;

use App\Helpers\PlatformFeeHelper;
use App\Http\Controllers\Api\StoreOrderController;
use App\Http\Controllers\StoreController;
use App\Models\Customer;
use App\Models\StoreProduct;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class IndividualStoreTest extends TestCase
{
    use DatabaseTransactions;

    private function buyer(): Customer
    {
        $customer = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Individual', 'last_name' => 'Seller',
            'email' => Str::uuid().'@example.test', 'password_hash' => bcrypt('secret'),
        ]);
        $this->actingAs($customer, 'api');
        return $customer;
    }

    public function test_individual_can_create_and_update_without_company_fields(): void
    {
        $this->buyer();
        $controller = app(StoreController::class);
        $response = $controller->store(Request::create('/', 'POST', ['store_name' => 'Individual '.Str::uuid()]));
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $store = $response->getData(true)['data'];
        $this->assertEmpty($store['company_name']);
        $this->assertEmpty($store['company_no']);
        $response = $controller->update(Request::create('/', 'PUT', ['store_name' => $store['store_name'], 'company_name' => null, 'company_no' => null]), $store['store_id']);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
    }

    public function test_store_order_uses_server_price_and_three_percent_fee(): void
    {
        $this->buyer();
        $product = StoreProduct::create(['slug' => (string) Str::uuid(), 'title' => 'Bulk pack', 'price' => 100, 'currency' => 'USD', 'is_active' => true]);
        $response = app(StoreOrderController::class)->createOrder(Request::create('/', 'POST', ['product_id' => $product->id, 'amount' => 1]));
        $this->assertSame(201, $response->getStatusCode());
        $data = $response->getData(true)['data'];
        $this->assertEquals(100, $data['amount']);
        $this->assertEquals(3, $data['fee_percent']);
        $this->assertEquals(3, $data['platform_fee']);
        $this->assertEquals(97, $data['seller_amount']);
        $this->assertSame('pending', $data['payment_status']);
    }

    public function test_store_fee_does_not_change_other_categories_and_rounds_correctly(): void
    {
        config(['commerce.platform_fee_percent' => 10, 'commerce.category_fee_percent.services' => 10]);
        $this->assertSame(10.0, PlatformFeeHelper::percent());
        $this->assertSame(10.0, PlatformFeeHelper::percent('services'));
        $this->assertSame(['fee_percent' => 3.0, 'platform_fee' => 0.6, 'seller_amount' => 19.39], PlatformFeeHelper::split(19.99, 'stores'));
    }

    public function test_store_page_lists_the_owners_approved_images_only(): void
    {
        $owner = $this->buyer();
        $userId = \App\Helpers\CommunityAuthHelper::usersUserId($owner);
        $base = ['user_id' => $userId, 'category_id' => null, 'description' => 'x', 'short_description' => 'x', 'image_category' => 'nature', 'license_type' => 'royalty_free', 'contact_name' => 'T', 'contact_email' => 't@example.test', 'main_image' => 'img/a.jpg', 'standard_price' => 12, 'currency' => 'GBP', 'is_active' => true];
        foreach (['verified' => 'Approved shot', 'pending' => 'Waiting shot', 'rejected' => 'Refused shot'] as $status => $title) {
            \Illuminate\Support\Facades\DB::table('images_adverts')->insert(array_merge($base, [
                'title' => $title, 'slug' => Str::slug($title).'-'.Str::random(5), 'verification_status' => $status,
                'created_at' => now(), 'updated_at' => now(),
            ]));
        }
        $response = app(StoreController::class)->myAds($owner->customer_id, Request::create('/', 'GET'));
        $titles = collect($response->getData(true)['data']['items'])->pluck('title')->all();
        $this->assertSame(['Approved shot'], $titles);
        $this->assertStringContainsString('storage/img/a.jpg', $response->getData(true)['data']['items'][0]['main_image']);
        $this->assertStringStartsWith('/images/', $response->getData(true)['data']['items'][0]['detail_path']);
    }

    public function test_catalogue_suggests_categories_for_products_and_services(): void
    {
        $cases = [
            ['Original UK street photography', 'Stock photos for websites', 'images-media'],
            ['Quick Fix Plumbing', 'Emergency plumber and electrician', 'home-trades'],
            ['Pixel Templates', 'Website template and app theme downloads', 'software-digital'],
            ['Sunrise Bakery', 'Fresh cake and bread baked daily', 'food'],
            ['Ada Ebooks', 'Guides and ebook downloads', 'books-media'],
        ];
        foreach ($cases as [$title, $text, $expected]) {
            $best = \App\Support\StoreCatalogue::best($title, $text);
            $this->assertSame($expected, $best['category'] ?? null, $title);
        }
        $this->assertNull(\App\Support\StoreCatalogue::best('Zzz', 'qqq'));
    }

    public function test_store_gets_a_category_automatically_when_none_is_chosen(): void
    {
        $this->buyer();
        $controller = app(StoreController::class);
        $response = $controller->store(Request::create('/', 'POST', [
            'store_name' => 'Clive Photo Library '.Str::random(5), 'category' => 'other',
            'description' => 'Original photographs to license as stock images',
        ]));
        $this->assertSame('images-media', $response->getData(true)['data']['category']);

        $kept = $controller->store(Request::create('/', 'POST', ['store_name' => 'Pets corner '.Str::random(5), 'category' => 'fashion']));
        $this->assertSame('fashion', $kept->getData(true)['data']['category']);
    }

    public function test_every_catalogue_category_is_well_formed(): void
    {
        foreach (\App\Support\StoreCatalogue::all() as $slug => $cat) {
            $this->assertNotEmpty($cat['name'], $slug);
            $this->assertContains($cat['type'], ['product', 'service', 'digital'], $slug);
            foreach ($cat['subcategories'] as $subSlug => $sub) {
                $this->assertNotEmpty($sub['keywords'], "$slug/$subSlug");
            }
        }
        $this->assertTrue(\App\Support\StoreCatalogue::exists('other'));
        $tree = app(StoreController::class)->catalogue()->getData(true)['data'];
        $this->assertGreaterThanOrEqual(20, count($tree));
    }
}
