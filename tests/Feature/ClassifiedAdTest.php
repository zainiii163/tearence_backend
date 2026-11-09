<?php

namespace Tests\Feature;

use App\Models\ClassifiedAd;
use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Classifieds: short written notices, with or without pictures. */
class ClassifiedAdTest extends TestCase
{
    use DatabaseTransactions;

    private function member(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Class', 'last_name' => 'Poster',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'), 'email_verified_at' => now(),
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['title' => 'Piano lessons', 'body' => 'Friendly piano lessons for beginners, evenings and weekends.', 'category' => 'services',
            'contact_name' => 'Ada', 'contact_email' => 'ada@example.test', 'country' => 'United Kingdom', 'city' => 'Leeds'];
    }

    public function test_member_posts_a_text_classified_without_pictures_and_it_is_listed(): void
    {
        $this->postJson('/api/v1/classified-ads', $this->payload(), $this->auth($this->member()))->assertStatus(201);

        $ad = ClassifiedAd::where('title', 'Piano lessons')->firstOrFail();
        $this->assertSame([], $ad->images ?? []);
        $this->assertTrue($ad->expires_at->between(now()->addDays(2), now()->addDays(4)));
        $this->assertContains('Piano lessons', collect($this->getJson('/api/v1/classified-ads?category=services')->assertOk()->json('data'))->pluck('title')->all());
    }

    public function test_pictures_are_optional_but_limited_and_text_is_limited(): void
    {
        // Each try uses a new member so the weekly posting limit does not get in the way
        $this->postJson('/api/v1/classified-ads', $this->payload(['images' => ['a.jpg', 'b.jpg']]), $this->auth($this->member()))->assertStatus(201);
        $this->postJson('/api/v1/classified-ads', $this->payload(['images' => ['1', '2', '3', '4']]), $this->auth($this->member()))->assertStatus(422);
        $this->postJson('/api/v1/classified-ads', $this->payload(['body' => str_repeat('x', 601)]), $this->auth($this->member()))->assertStatus(422);
        $this->postJson('/api/v1/classified-ads', $this->payload(['contact_email' => null, 'contact_phone' => null]), $this->auth($this->member()))->assertStatus(422);
    }

    public function test_expired_and_removed_classifieds_are_not_listed_and_only_the_owner_can_remove(): void
    {
        $owner = $this->member();
        $this->postJson('/api/v1/classified-ads', $this->payload(['title' => 'Old notice']), $this->auth($owner))->assertStatus(201);
        $ad = ClassifiedAd::where('title', 'Old notice')->firstOrFail();

        $this->deleteJson('/api/v1/classified-ads/'.$ad->id, [], $this->auth($this->member()))->assertStatus(404);

        $ad->update(['expires_at' => now()->subHour()]);
        $this->assertNotContains('Old notice', collect($this->getJson('/api/v1/classified-ads')->json('data'))->pluck('title')->all());

        $this->deleteJson('/api/v1/classified-ads/'.$ad->id, [], $this->auth($owner))->assertOk();
        $this->assertSame('removed', $ad->fresh()->status);
    }
}
