<?php

namespace Tests\Feature;

use App\Services\AdvertDraftService;
use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AdvertDraftTest extends TestCase
{
    use DatabaseTransactions;

    private function draft(string $text): array
    {
        return app(AdvertDraftService::class)->draft($text);
    }

    public function test_it_pulls_price_location_condition_and_title(): void
    {
        $d = $this->draft('Selling my iPhone 13, like new, black, £450 negotiable, Manchester');

        $this->assertTrue($d['supported']);
        $this->assertSame(450.0, (float) $d['fields']['price']);
        $this->assertSame('GBP', $d['fields']['currency']);
        $this->assertSame('Manchester', $d['fields']['city']);
        $this->assertSame('United Kingdom', $d['fields']['country']);
        $this->assertSame('like_new', $d['fields']['condition']);
        $this->assertTrue($d['fields']['negotiable']);
        $this->assertStringStartsWith('iPhone 13', $d['fields']['title']);
        $this->assertSame([], array_diff($d['missing'], ['category']));
    }

    public function test_missing_details_are_reported_not_invented(): void
    {
        $d = $this->draft('I have a sofa to sell');

        $this->assertContains('price', $d['missing']);
        $this->assertContains('location', $d['missing']);
        $this->assertArrayNotHasKey('price', $d['fields']);
    }

    public function test_other_listing_types_point_to_their_own_form(): void
    {
        $d = $this->draft('We are hiring a sales assistant, apply now');

        $this->assertFalse($d['supported']);
        $this->assertSame('jobs', $d['vertical']);
    }

    public function test_endpoint_needs_sign_in(): void
    {
        $this->postJson('/api/v1/ai-post-assistant/draft', ['brief' => 'Selling a bike for 90 in Leeds'])->assertUnauthorized();
    }

    public function test_signed_in_member_gets_a_draft_with_their_own_details(): void
    {
        $c = Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Dev',
            'last_name' => 'Member',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ]);

        $this->postJson('/api/v1/ai-post-assistant/draft', ['brief' => 'Selling a mountain bike for $200 in Leeds'], [
            'Authorization' => 'Bearer '.JWTAuth::fromUser($c),
        ])->assertOk()
            ->assertJsonPath('data.fields.price', 200)
            ->assertJsonPath('data.fields.currency', 'USD')
            ->assertJsonPath('data.fields.seller_email', $c->email)
            ->assertJsonPath('data.fields.sellerName', 'Dev Member');
    }
}
