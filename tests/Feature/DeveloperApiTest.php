<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeveloperApiKey;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Developer page (Clive, Oct 2026): members sign in, create API keys and call the
 * adverts / Social Hub / templates endpoints from their own apps with the key.
 */
class DeveloperApiTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Dev',
            'last_name' => 'Member',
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

    private function key(string $plain): array
    {
        $this->app['auth']->forgetGuards();

        return ['X-Api-Key' => $plain];
    }

    public function test_member_creates_lists_and_revokes_keys(): void
    {
        $c = $this->customer();

        $created = $this->postJson('/api/v1/developer/keys', ['name' => 'My shop app'], $this->auth($c))
            ->assertCreated()->json('data');

        $this->assertStringStartsWith('wwa_live_', $created['key']);
        $this->assertDatabaseMissing('developer_api_keys', ['key_hash' => $created['key']]);

        $listed = $this->getJson('/api/v1/developer/keys', $this->auth($c))->assertOk()->json('data');
        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('key', $listed[0]);

        $this->deleteJson('/api/v1/developer/keys/'.$created['id'], [], $this->auth($c))->assertOk();
        $this->getJson('/api/v1/developer/me', $this->key($created['key']))->assertUnauthorized();
    }

    public function test_key_signs_the_app_in_as_its_owner(): void
    {
        $c = $this->customer();
        [, $plain] = DeveloperApiKey::issue($c->customer_id, 'CLI');

        $this->getJson('/api/v1/developer/me', $this->key($plain))
            ->assertOk()->assertJsonPath('data.customer_id', $c->customer_id);

        $this->getJson('/api/v1/developer/me', ['Authorization' => 'Bearer '.$plain])->assertOk();
        $this->getJson('/api/v1/developer/adverts', $this->key($plain))->assertOk();
        $this->getJson('/api/v1/developer/templates', $this->key($plain))->assertOk();
    }

    public function test_missing_or_wrong_key_is_rejected(): void
    {
        $this->getJson('/api/v1/developer/me')->assertUnauthorized()->assertJsonPath('code', 'INVALID_API_KEY');
        $this->getJson('/api/v1/developer/me', $this->key('wwa_live_nope'))->assertUnauthorized();

        // A website login token is not a developer key
        $this->getJson('/api/v1/developer/me', $this->auth($this->customer()))->assertUnauthorized();
    }

    public function test_one_member_cannot_revoke_another_members_key(): void
    {
        $owner = $this->customer();
        [$key] = DeveloperApiKey::issue($owner->customer_id, 'Owner key');

        $this->deleteJson('/api/v1/developer/keys/'.$key->id, [], $this->auth($this->customer()))->assertNotFound();
        $this->assertNull($key->fresh()->revoked_at);
    }

    public function test_share_links_cover_the_main_platforms(): void
    {
        $c = $this->customer();
        [, $plain] = DeveloperApiKey::issue($c->customer_id, 'Share');

        $links = $this->postJson('/api/v1/developer/share-links', [
            'url' => 'https://worldwideadverts.info/business/41',
            'text' => 'Book Writting Ltd',
        ], $this->key($plain))->assertOk()->json('data');

        foreach (['facebook', 'x', 'linkedin', 'whatsapp', 'telegram', 'pinterest', 'reddit', 'email'] as $platform) {
            $this->assertStringContainsString('worldwideadverts.info', urldecode($links[$platform]));
        }
    }

    public function test_app_posts_an_advert_with_a_key(): void
    {
        $category = \Illuminate\Support\Facades\DB::table('buysell_categories')->whereNull('parent_id')->value('id');
        if (! $category) {
            $this->markTestSkipped('No buy & sell categories in this database.');
        }

        $c = $this->customer();
        $c->forceFill(['email_verified_at' => now()])->save();
        [, $plain] = DeveloperApiKey::issue($c->customer_id, 'Poster');

        $this->postJson('/api/v1/developer/adverts', [
            'title' => 'ZZ API test bike',
            'description' => 'Posted from a developer app.',
            'category_id' => $category,
            'condition' => 'good',
            'price' => 120,
            'country' => 'United Kingdom',
            'seller_name' => 'Dev Member',
            'seller_email' => $c->email,
            'preferred_contact' => 'email',
        ], $this->key($plain))->assertSuccessful();

        $this->assertDatabaseHas('buysell_adverts', ['title' => 'ZZ API test bike', 'user_id' => $c->customer_id]);
    }
}
