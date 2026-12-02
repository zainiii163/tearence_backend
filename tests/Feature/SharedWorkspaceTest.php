<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\UserAdvertInventoryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class SharedWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private function member(): Customer
    {
        return Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'QA', 'last_name' => 'Member', 'email' => Str::random(12).'@example.test', 'password_hash' => bcrypt('secret')]);
    }

    private function headers(Customer $customer): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($customer)];
    }

    public function test_social_links_are_saved_only_for_signed_in_account(): void
    {
        $me = $this->member();
        $other = $this->member();
        $this->putJson('/api/v1/dashboard/social-profile', ['customer_id' => $other->customer_id, 'display_name' => 'QA Business', 'social_links' => [['platform' => 'linkedin', 'url' => 'https://www.linkedin.com/company/qa-test/']]], $this->headers($me))->assertOk()->assertJsonPath('data.id', $me->customer_id)->assertJsonPath('data.social_links.0.platform', 'linkedin');
        $this->assertDatabaseMissing('member_public_profiles', ['customer_id' => $other->customer_id]);
    }

    public function test_social_platform_label_cannot_hide_a_different_domain(): void
    {
        $this->putJson('/api/v1/dashboard/social-profile', ['display_name' => 'QA', 'social_links' => [['platform' => 'facebook', 'url' => 'https://facebook.com.evil.example/profile']]], $this->headers($this->member()))->assertStatus(422);
    }

    public function test_social_links_reject_script_urls(): void
    {
        $this->putJson('/api/v1/dashboard/social-profile', ['display_name' => 'QA', 'social_links' => [['platform' => 'website', 'url' => 'javascript:alert(1)']]], $this->headers($this->member()))->assertStatus(422);
    }

    public function test_public_profile_exposes_no_private_contact_or_verification_fields(): void
    {
        $me = $this->member();
        DB::table('member_public_profiles')->insert(['customer_id' => $me->customer_id, 'display_name' => 'My business', 'social_links' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $response = $this->getJson('/api/v1/members/'.$me->customer_id)->assertOk()->assertJsonPath('data.wwa_path', '/members/'.$me->customer_id);
        $this->assertSame(['id', 'display_name', 'wwa_path', 'social_links'], array_keys($response->json('data')));
        $this->assertStringNotContainsString($me->email, $response->getContent());
    }

    public function test_orders_include_only_the_authenticated_buyer(): void
    {
        $me = $this->member();
        $other = $this->member();
        foreach ([$me, $other] as $customer) {
            DB::table('book_advert_purchases')->insert(['customer_id' => $customer->customer_id, 'book_id' => DB::table('books')->value('id'), 'title' => 'Order '.$customer->customer_id, 'format' => 'ebook', 'price_paid' => 15, 'currency' => 'USD', 'payment_status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        }
        $r = $this->getJson('/api/v1/dashboard/orders?category=books&side=buying', $this->headers($me))->assertOk();
        $this->assertSame(['Order '.$me->customer_id], array_column($r->json('data.data'), 'title'));
    }

    public function test_sales_of_templates_use_parent_owner_not_another_account(): void
    {
        $me = $this->member();
        $other = $this->member();
        $template = DB::table('business_templates')->insertGetId(['user_id' => $other->customer_id, 'title' => 'QA Template', 'slug' => Str::random(15), 'vertical' => 'software', 'category_slug' => 'default', 'status' => 'active', 'price' => 10, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('template_purchases')->insert(['customer_id' => $me->customer_id, 'business_template_id' => $template, 'title' => 'QA purchase', 'price_paid' => 10, 'payment_status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->getJson('/api/v1/dashboard/orders?category=software&side=selling', $this->headers($me))->assertOk();
        $this->assertSame(0, $r->json('data.total'));
    }

    public function test_disabled_ai_does_not_make_any_provider_call(): void
    {
        config(['dashboard_advert_ai.enabled' => false]);
        Http::fake();
        $this->postJson('/api/v1/dashboard/advert-draft', ['category' => 'books', 'brief' => 'A book about growing vegetables.'], $this->headers($this->member()))->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_enabled_ai_only_returns_a_reviewable_draft_and_drops_invented_urls(): void
    {
        config(['dashboard_advert_ai.enabled' => true, 'dashboard_advert_ai.key' => 'qa-mocked-key']);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['title' => 'Gardening book', 'description' => 'Learn about gardening.', 'website' => 'https://invented.example'])]]]])]);
        $this->postJson('/api/v1/dashboard/advert-draft', ['category' => 'books', 'brief' => 'A book about growing vegetables.'], $this->headers($this->member()))->assertOk()->assertJsonPath('data.website', '')->assertJsonPath('data.title', 'Gardening book');
        Http::assertSentCount(1);
    }

    public function test_legacy_classified_edit_rejects_other_owners(): void
    {
        $this->putJson('/api/v1/dashboard/adverts/legacy/999999999', ['title' => 'Changed'], $this->headers($this->member()))->assertNotFound();
    }

    public function test_order_hub_rejects_unsupported_roles(): void
    {
        $this->getJson('/api/v1/dashboard/orders?side=admin', $this->headers($this->member()))->assertStatus(422);
    }

    public function test_advert_costs_use_owner_verified_payments_not_product_prices(): void
    {
        $me = $this->member();
        $other = $this->member();
        $userId = \App\Helpers\CommunityAuthHelper::usersUserId($me);
        $ad = \App\Models\PromotedAdvert::forceCreate(['user_id' => $userId, 'title' => 'Cost test', 'description' => 'QA advert', 'advert_type' => 'product', 'country' => 'UK', 'main_image' => 'test.jpg', 'seller_name' => 'QA', 'phone' => '123456789', 'email' => $me->email, 'promotion_tier' => 'promoted_basic', 'promotion_price' => 25, 'price' => 9999, 'status' => 'pending']);
        foreach ([[$me, 25], [$other, 900]] as [$customer,$amount]) {
            DB::table('verified_payment_references')->insert(['payment_id' => 'QA-'.Str::random(20), 'provider' => 'paypal', 'status' => 'completed', 'amount' => $amount, 'currency' => 'USD', 'purchase_type' => 'promoted_advert', 'purchase_id' => $ad->id, 'user_id' => $customer->customer_id, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $row = app(UserAdvertInventoryService::class)->forCustomer($me)->all()->first(fn ($r) => $r['type'] === 'promoted' && (int) $r['id'] === $ad->id);
        $this->assertSame([['currency' => 'USD', 'amount' => 25.0]], $row['verified_spend']);
        $this->assertSame(25.0, (float) $row['advert_invoice_amount']);
        $this->assertSame(9999.0, $row['price']);
    }

    public function test_unpublished_member_profile_is_not_exposed_by_guessing_ids(): void
    {
        $this->getJson('/api/v1/members/'.$this->member()->customer_id)->assertNotFound();
    }

    public function test_external_book_adverts_cannot_start_wwa_checkout(): void
    {
        $me = $this->member();
        $userId = \App\Helpers\CommunityAuthHelper::usersUserId($me);
        $book = \App\Models\Book::forceCreate(['user_id' => $userId, 'title' => 'External book', 'slug' => Str::random(15), 'description' => 'A book advertised elsewhere', 'author_name' => 'QA', 'genre' => 'fiction', 'format' => 'paperback', 'book_type' => 'fiction', 'language' => 'English', 'content_kind' => 'advert', 'country' => 'UK', 'status' => 'active', 'price' => 10, 'currency' => 'USD', 'purchase_links' => [['platform' => 'Bookwritting', 'url' => 'https://bookwritting.com/book']]]);
        $this->postJson('/api/v1/books-adverts/'.$book->id.'/purchase', [], $this->headers($me))->assertStatus(422)->assertJsonPath('message', 'This is an external book advert. Use its advertiser purchase link.');
    }

    public function test_promoted_inventory_uses_the_linked_users_owner(): void
    {
        $me = $this->member();
        $linked = \App\Helpers\CommunityAuthHelper::usersUserId($me);
        $ad = \App\Models\PromotedAdvert::forceCreate(['user_id' => $linked, 'title' => 'My promoted ad', 'description' => 'QA', 'advert_type' => 'product', 'country' => 'UK', 'main_image' => 'test.jpg', 'seller_name' => 'QA', 'phone' => '123456789', 'email' => $me->email, 'promotion_tier' => 'promoted_basic', 'promotion_price' => 25, 'status' => 'pending']);
        $this->getJson('/api/v1/promoted-adverts/my-adverts', $this->headers($me))->assertOk()->assertJsonPath('data.data.0.id', $ad->id);
    }

    public function test_paid_advert_keeps_category_and_requires_server_priced_payment(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\EnsureVerifiedToPost::class);
        $me = $this->member();
        $price = app(\App\Services\PromoPricingService::class)->priceForTier('paid', 'featured');
        $this->postJson('/api/v1/featured-adverts', ['title' => 'QA external advert', 'description' => 'A book promoted on another website', 'category_id' => 'books', 'advert_type' => 'product', 'country' => 'United Kingdom', 'city' => 'London', 'contact_name' => 'QA', 'contact_email' => $me->email, 'website' => 'https://bookwritting.com/book', 'upsell_tier' => 'paid', 'upsell_price' => 0], $this->headers($me))->assertCreated()->assertJsonPath('payment_required', true)->assertJsonPath('amount', (int) $price)->assertJsonPath('data.marketplace_category', 'books')->assertJsonPath('data.upsell_tier', 'paid')->assertJsonPath('data.is_active', false);
    }

    public function test_editing_a_paid_advert_cannot_upgrade_its_tier_without_payment(): void
    {
        $me = $this->member();
        $ad = \App\Models\FeaturedAdvert::forceCreate(['customer_id' => $me->customer_id, 'title' => 'QA Paid', 'advert_type' => 'product', 'country' => 'UK', 'city' => 'London', 'contact_name' => 'QA', 'contact_email' => $me->email, 'upsell_tier' => 'paid', 'upsell_price' => 10, 'payment_status' => 'paid', 'is_active' => true, 'starts_at' => now(), 'expires_at' => now()->addDays(15)]);
        $this->putJson('/api/v1/featured-adverts/'.$ad->id, ['upsell_tier' => 'sponsored', 'upsell_price' => 0], $this->headers($me))->assertStatus(422);
        $this->assertSame('paid', $ad->fresh()->upsell_tier);
    }

    public function test_editing_content_cannot_extend_advert_expiry_or_rewrite_its_invoice(): void
    {
        $me = $this->member();
        $expiry = now()->addDays(15);
        $ad = \App\Models\FeaturedAdvert::forceCreate(['customer_id' => $me->customer_id, 'title' => 'QA Paid', 'advert_type' => 'product', 'country' => 'UK', 'city' => 'London', 'contact_name' => 'QA', 'contact_email' => $me->email, 'upsell_tier' => 'paid', 'upsell_price' => 10, 'payment_status' => 'paid', 'is_active' => true, 'starts_at' => now(), 'expires_at' => $expiry]);
        $this->putJson('/api/v1/featured-adverts/'.$ad->id, ['title' => 'Changed title', 'upsell_price' => 0, 'expires_at' => now()->addYear()->toIso8601String()], $this->headers($me))->assertOk();
        $this->assertSame('10.00', $ad->fresh()->upsell_price);
        $this->assertSame($expiry->format('Y-m-d H:i:s'), $ad->fresh()->expires_at->format('Y-m-d H:i:s'));
    }
}
