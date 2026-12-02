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
}
