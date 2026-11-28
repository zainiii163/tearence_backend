<?php

namespace Tests\Feature;

use App\Models\{Book, Customer, Property, Service, ServiceCategory};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Mail, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Normal member submissions, publication, search and removal; all records roll back. */
class MarketplaceQaTest extends TestCase
{
    use DatabaseTransactions;

    private function auth(): array
    {
        Mail::fake();
        Storage::fake('public');
        $user = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'QA', 'last_name' => 'Member',
            'email' => Str::random(12).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
    }

    public function test_book_upload_submission_publication_search_and_expiry(): void
    {
        $headers = $this->auth();
        $title = 'Walnut joinery handbook '.Str::random(10);
        $response = $this->postJson('/api/v1/books-adverts', [
            'title' => $title, 'description' => 'A practical handbook covering cabinet construction and joinery.',
            'price' => 12, 'currency' => 'GBP', 'book_type' => 'non-fiction', 'genre' => 'Non-Fiction',
            'content_kind' => 'book', 'author_name' => 'Alex', 'country' => 'GB', 'language' => 'en',
            'format' => 'paperback', 'cover_image' => UploadedFile::fake()->image('cover.jpg'),
        ], $headers)->assertCreated();
        $book = Book::where('title', $title)->firstOrFail();
        $this->assertSame('pending', $book->status);
        Storage::disk('public')->assertExists($book->cover_image);
        $this->getJson('/api/v1/books-adverts/'.$book->slug)->assertNotFound();
        $book->forceFill(['status' => 'active', 'expires_at' => now()->addDay()])->save();
        $this->getJson('/api/v1/books-adverts/'.$book->slug)->assertOk()->assertJsonPath('data.title', $title);
        $this->getJson('/api/v1/books-adverts?search='.urlencode($title), $headers)->assertOk()->assertSee($title);
        $book->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->getJson('/api/v1/books-adverts/'.$book->slug)->assertNotFound();
        $this->getJson('/api/v1/books-adverts?search='.urlencode($title), $headers)->assertOk()->assertDontSee($title);
    }

    public function test_service_submission_search_and_pausing(): void
    {
        $headers = $this->auth();
        $title = 'Walnut cabinet repair '.Str::random(10);
        $response = $this->postJson('/api/v1/services', [
            'title' => $title, 'description' => 'Repair and restore wooden cabinets with careful hand finishing and joinery.',
            'category_id' => ServiceCategory::whereNotNull('parent_id')->where('is_active', true)->value('id'),
            'starting_price' => 25, 'starting_price_usd' => 30, 'currency' => 'GBP',
            'country' => 'United Kingdom', 'city' => 'York', 'service_type' => 'local',
        ], $headers)->assertCreated();
        $service = Service::where('title', $title)->firstOrFail();
        $service->forceFill(['status' => 'active'])->save();
        $this->getJson('/api/v1/services/'.$service->slug)->assertOk()->assertJsonPath('data.title', $title);
        $this->getJson('/api/v1/services?search='.urlencode($title), $headers)->assertOk()->assertSee($title);
        $service->forceFill(['status' => 'paused'])->save();
        $this->getJson('/api/v1/services/'.$service->slug)->assertNotFound();
        $this->getJson('/api/v1/services?search='.urlencode($title), $headers)->assertOk()->assertDontSee($title);
    }

    public function test_property_submission_search_and_sold_visibility(): void
    {
        $headers = $this->auth();
        $title = 'Riverside home '.Str::random(10);
        $this->postJson('/api/v1/properties', [
            'title' => $title, 'description' => 'A riverside house with a garden and two bedrooms.',
            'category' => 'buy', 'property_type' => 'residential', 'country' => 'United Kingdom', 'city' => 'York',
            'price' => 200000, 'currency' => 'GBP', 'bedrooms' => 2, 'bathrooms' => 1, 'property_size' => 90,
            'seller_name' => 'Alex', 'seller_email' => 'seller@example.test', 'seller_phone' => '123',
            'cover_image' => UploadedFile::fake()->image('house.jpg'),
        ], $headers)->assertCreated();
        $property = Property::where('title', $title)->firstOrFail();
        Storage::disk('public')->assertExists($property->cover_image);
        $property->forceFill(['active' => true, 'approved' => true])->save();
        $this->getJson('/api/v1/properties/'.$property->id)->assertOk()->assertJsonPath('data.title', $title);
        $this->getJson('/api/v1/properties?search='.urlencode($title), $headers)->assertOk()->assertSee($title);
        $property->forceFill(['sold_at' => now(), 'sale_status' => 'sold'])->save();
        $this->getJson('/api/v1/properties/'.$property->id)->assertNotFound();
        $this->getJson('/api/v1/properties?search='.urlencode($title), $headers)->assertOk()->assertDontSee($title);
    }
}
