<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Downloadable (ebook) and physical books: claim, order and download. */
class BookPurchaseDownloadTest extends TestCase
{
    use DatabaseTransactions;

    private function member(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Reader',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function book(array $over = []): Book
    {
        $slug = 'test-book-'.Str::random(8);

        return Book::create($over + [
            'title' => 'Test book', 'slug' => $slug, 'description' => 'd', 'price' => 0, 'is_free' => true,
            'currency' => 'USD', 'book_type' => 'non-fiction', 'content_kind' => 'book', 'genre' => 'Business',
            'author_name' => 'Test Author', 'country' => 'GB', 'language' => 'en', 'format' => 'ebook',
            'status' => 'active', 'advert_type' => 'standard', 'user_id' => 1,
        ]);
    }

    public function test_free_downloadable_book_can_be_claimed_and_downloaded(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('books/digital/test.pdf', '%PDF-1.4 test');
        $book = $this->book(['digital_file' => 'books/digital/test.pdf']);

        $res = $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", [], $this->auth($this->member()))
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'completed')
            ->assertJsonPath('data.fulfillment', 'digital');

        $token = $res->json('data.download_token');
        $this->assertNotEmpty($token);
        $this->get("/api/v1/books-adverts/purchases/download/{$token}")->assertOk()->assertDownload('test.pdf');
    }

    public function test_paid_downloadable_book_stays_locked_until_paid(): void
    {
        $book = $this->book(['price' => 4.99, 'is_free' => false]);

        $res = $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", [], $this->auth($this->member()))
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'pending')
            ->assertJsonPath('data.fulfillment', 'digital');

        $token = \DB::table('book_advert_purchases')->where('id', $res->json('data.purchase_id'))->value('download_token');
        $this->get("/api/v1/books-adverts/purchases/download/{$token}")->assertStatus(403);
    }

    public function test_physical_book_order_is_fulfilled_by_the_seller(): void
    {
        $book = $this->book(['price' => 12.99, 'is_free' => false, 'format' => 'paperback']);

        $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", ['format' => 'paperback'], $this->auth($this->member()))
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'pending')
            ->assertJsonPath('data.fulfillment', 'seller');
    }
}
