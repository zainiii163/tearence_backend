<?php

namespace Tests\Feature;

use App\Http\Controllers\ListingController;
use App\Http\Controllers\StoreController;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Listing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreProductListingTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        $customer = Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Store',
            'last_name' => 'Seller',
            'email' => Str::uuid().'@example.test',
            'password_hash' => bcrypt('secret'),
            'user_type' => 'business',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        $this->actingAs($customer, 'api');

        return $customer;
    }

    private function createStore(Customer $owner): array
    {
        $response = app(StoreController::class)->store(Request::create('/', 'POST', [
            'store_name' => 'QA Product Store '.Str::random(5),
            'category' => 'images-media',
        ]));
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());

        return $response->getData(true)['data'];
    }

    private function postProduct(array $overrides = [])
    {
        $category = Category::query()->firstOrFail();
        $currency = Currency::query()->firstOrFail();

        return app(ListingController::class)->store(Request::create('/', 'POST', array_merge([
            'title' => 'Framed harbour print '.Str::random(4),
            'description' => 'Signed archival print posted from the store dashboard.',
            'category_id' => $category->category_id,
            'currency_id' => $currency->currency_id,
            'price' => 45.5,
            'is_store' => true,
            'status' => 'active',
        ], $overrides)));
    }

    public function test_business_owner_can_post_a_store_product_without_a_location_and_it_awaits_approval(): void
    {
        Storage::fake('listings');
        $owner = $this->customer();
        $this->createStore($owner);

        $response = $this->postProduct([
            'images' => ['data:image/png;base64,'.base64_encode('fake-image-bytes')],
        ]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $listing = Listing::query()->findOrFail($response->getData(true)['data']['listing']['listing_id']);

        $this->assertSame($owner->customer_id, $listing->customer_id);
        $this->assertTrue((bool) $listing->is_store);
        $this->assertSame('active', $listing->status);
        $this->assertSame('pending', $listing->approval_status, 'New store products must stay pending until moderated.');
        $this->assertNull($listing->location_id);
        $this->assertCount(1, $listing->attachments);
        Storage::disk('listings')->assertExists($listing->attachments[0]);

        $storefront = app(StoreController::class)->myAds($owner->customer_id, Request::create('/', 'GET'));
        $this->assertSame([], $storefront->getData(true)['data']['items'], 'Pending products are not public.');
    }

    public function test_approved_store_product_appears_on_public_storefront_with_currency(): void
    {
        $owner = $this->customer();
        $this->createStore($owner);
        $created = $this->postProduct();
        $listing = Listing::query()->findOrFail($created->getData(true)['data']['listing']['listing_id']);

        $listing->approval_status = 'approved';
        $listing->save();

        $storefront = app(StoreController::class)->myAds($owner->customer_id, Request::create('/', 'GET'));
        $items = $storefront->getData(true)['data']['items'];

        $this->assertCount(1, $items);
        $this->assertSame($listing->title, $items[0]['title']);
        $this->assertEquals(45.5, $items[0]['price']);
        $this->assertNotEmpty($items[0]['currency']['code']);
    }

    public function test_my_listings_can_be_filtered_to_store_products_only(): void
    {
        $owner = $this->customer();
        $this->createStore($owner);
        $storeListing = Listing::query()->findOrFail(
            $this->postProduct(['title' => 'Store-only product'])->getData(true)['data']['listing']['listing_id']
        );

        $otherListing = Listing::query()->create([
            'customer_id' => $owner->customer_id,
            'category_id' => $storeListing->category_id,
            'title' => 'Ordinary classified',
            'description' => 'Not a store product',
            'price' => 5,
            'is_store' => false,
            'status' => 'active',
            'approval_status' => 'pending',
        ]);

        $filtered = app(ListingController::class)->myListing(Request::create('/', 'GET', ['is_store' => '1']));
        $this->assertSame(200, $filtered->getStatusCode());
        $ids = collect($filtered->getData(true)['data']['items'])->pluck('listing_id')->all();
        $this->assertContains($storeListing->listing_id, $ids);
        $this->assertNotContains($otherListing->listing_id, $ids);

        $all = app(ListingController::class)->myListing(Request::create('/', 'GET'));
        $allIds = collect($all->getData(true)['data']['items'])->pluck('listing_id')->all();
        $this->assertContains($otherListing->listing_id, $allIds);
    }

    public function test_another_user_cannot_edit_or_delete_the_owners_store_product(): void
    {
        $owner = $this->customer();
        $this->createStore($owner);
        $listing = Listing::query()->findOrFail(
            $this->postProduct(['title' => 'Owner product'])->getData(true)['data']['listing']['listing_id']
        );

        $this->customer();
        $update = app(ListingController::class)->update(
            Request::create('/', 'PUT', ['title' => 'Hijacked title', 'is_store' => true]),
            $listing->listing_id
        );
        $this->assertSame(403, $update->getStatusCode(), $update->getContent());

        $delete = app(ListingController::class)->destroy($listing->listing_id);
        $this->assertSame(403, $delete->getStatusCode(), $delete->getContent());

        $listing->refresh();
        $this->assertSame('Owner product', $listing->title);
    }

    public function test_owner_can_update_and_delete_their_store_product(): void
    {
        Storage::fake('listings');
        $owner = $this->customer();
        $this->createStore($owner);
        $listing = Listing::query()->findOrFail(
            $this->postProduct(['title' => 'Original product'])->getData(true)['data']['listing']['listing_id']
        );

        $update = app(ListingController::class)->update(
            Request::create('/', 'PUT', [
                'title' => 'Updated product',
                'description' => 'Fresh description',
                'price' => 59.99,
                'category_id' => $listing->category_id,
                'currency_id' => $listing->currency_id,
                'is_store' => true,
                'status' => 'active',
            ]),
            $listing->listing_id
        );
        $this->assertSame(200, $update->getStatusCode(), $update->getContent());
        $listing->refresh();
        $this->assertSame('Updated product', $listing->title);
        $this->assertSame('59.99', (string) $listing->price);
        $this->assertTrue((bool) $listing->is_store);

        $delete = app(ListingController::class)->destroy($listing->listing_id);
        $this->assertSame(200, $delete->getStatusCode(), $delete->getContent());
        $this->assertNull(Listing::query()->find($listing->listing_id));
    }
}
