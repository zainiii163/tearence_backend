<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Business page: cover image and services with description and image (Clive, Nov 2026). */
class BusinessServicesTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Ada',
            'last_name' => 'Owner',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function business(Customer $owner): CustomerBusiness
    {
        return CustomerBusiness::create([
            'customer_id' => $owner->customer_id,
            'business_name' => 'Test Games Ltd',
            'business_phone_number' => '123',
            'business_address' => 'London',
            'business_email' => $owner->email,
            'slug' => Str::random(12),
        ]);
    }

    public function test_owner_can_upload_a_service_image(): void
    {
        Storage::fake('public');
        $owner = $this->customer();
        $biz = $this->business($owner);

        $res = $this->postJson("/api/v1/business/{$biz->id}/service-image", [
            'image' => UploadedFile::fake()->image('game.jpg', 400, 300),
        ], $this->auth($owner))->assertOk();

        $this->assertStringStartsWith('business/services/', $res->json('data.path'));
        Storage::disk('public')->assertExists($res->json('data.path'));
    }

    public function test_other_users_cannot_upload_to_someone_elses_business(): void
    {
        Storage::fake('public');
        $biz = $this->business($this->customer());

        $this->postJson("/api/v1/business/{$biz->id}/service-image", [
            'image' => UploadedFile::fake()->image('game.jpg'),
        ], $this->auth($this->customer()))->assertForbidden();
    }

    public function test_cover_image_and_service_items_are_saved(): void
    {
        Storage::fake('public');
        $owner = $this->customer();
        $biz = $this->business($owner);

        $this->post("/api/v1/business/{$biz->id}", [
            '_method' => 'PUT',
            'business_name' => 'Test Games Ltd',
            'business_phone_number' => '123',
            'business_address' => 'London',
            'business_email' => $owner->email,
            'business_cover' => UploadedFile::fake()->image('cover.jpg', 1200, 400),
            'category_profile' => json_encode(['service_items' => [
                ['title' => 'Free online games', 'description' => 'Play free games.', 'image' => 'business/services/a.jpg'],
            ], 'promotions' => [
                ['title' => 'Half price game development', 'description' => 'Limited offer.', 'valid_until' => '2027-01-31'],
            ]]),
        ], $this->auth($owner))->assertOk();

        $biz->refresh();
        $this->assertStringStartsWith('business/covers/', $biz->cover_image);
        $this->assertSame('Free online games', $biz->category_profile['service_items'][0]['title']);
        $this->assertSame('Half price game development', $biz->category_profile['promotions'][0]['title']);
    }
}
