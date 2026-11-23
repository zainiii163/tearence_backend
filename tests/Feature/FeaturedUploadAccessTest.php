<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Featured advert pictures can only be uploaded by a logged-in member. */
class FeaturedUploadAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guests_cannot_upload(): void
    {
        Storage::fake('public');

        $this->postJson('/api/v1/featured-adverts/upload-image', ['image' => UploadedFile::fake()->image('a.jpg')])
            ->assertUnauthorized();

        $this->assertSame([], Storage::disk('public')->allFiles('featured-adverts'));
    }

    public function test_members_can_upload(): void
    {
        Storage::fake('public');
        $member = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'A', 'last_name' => 'B',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x'),
        ]);

        $this->postJson('/api/v1/featured-adverts/upload-image', ['image' => UploadedFile::fake()->image('a.jpg')], ['Authorization' => 'Bearer '.JWTAuth::fromUser($member)])
            ->assertOk()->assertJsonPath('success', true);
    }
}
