<?php

namespace Tests\Feature;

use App\Models\AffiliateApplication;
use App\Models\AffiliateCategory;
use App\Models\AffiliateHopClick;
use App\Models\BusinessAffiliateOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Sales and subscriber commission rules for partner affiliate offers (Clive, Nov 2026). */
class AffiliateCommissionBasisTest extends TestCase
{
    use DatabaseTransactions;

    private function makeOffer(string $basis): array
    {
        $user = User::query()->orderBy('user_id')->firstOrFail();
        $category = AffiliateCategory::query()->firstOrFail();

        $offer = BusinessAffiliateOffer::create([
            'user_id' => $user->user_id,
            'affiliate_category_id' => $category->id,
            'business_name' => 'Test Partner Ltd',
            'product_service_title' => 'Test offer '.uniqid(),
            'description' => 'Test',
            'country' => 'United Kingdom',
            'commission_type' => 'percentage',
            'commission_rate' => 10,
            'commission_basis' => $basis,
            'cookie_duration' => 30,
            'tracking_link' => 'https://example.org/x',
            'business_email' => 'partner@example.org',
            'status' => 'approved',
            'payment_status' => 'paid',
            'is_active' => true,
        ]);

        $application = AffiliateApplication::create([
            'business_affiliate_offer_id' => $offer->id,
            'user_id' => $user->user_id,
            'status' => 'approved',
            'tracking_code' => 'T'.strtoupper(substr(md5(uniqid()), 0, 10)),
        ]);
        AffiliateHopClick::create(['affiliate_application_id' => $application->id, 'ip' => '127.0.0.1']);

        return [$offer->fresh(), $application];
    }

    private function postback(BusinessAffiliateOffer $offer, AffiliateApplication $app, array $data)
    {
        return $this->withHeaders(['X-WWA-Postback-Token' => $offer->postback_token])
            ->postJson('/api/v1/affiliates/conversions/postback', ['tracking_code' => $app->tracking_code] + $data);
    }

    public function test_sale_offer_pays_ten_percent_of_each_sale(): void
    {
        [$offer, $app] = $this->makeOffer('sale');

        $this->postback($offer, $app, ['amount' => 15, 'order_id' => 'A1'])->assertOk()->assertJsonPath('data.commission', 1.5);
        $this->postback($offer, $app, ['amount' => 12, 'order_id' => 'A2'])->assertOk()->assertJsonPath('data.commission', 1.2);
    }

    public function test_subscription_offer_pays_once_per_new_subscriber(): void
    {
        [$offer, $app] = $this->makeOffer('first_subscription');

        $this->postback($offer, $app, ['amount' => 29, 'order_id' => 'S1'])->assertStatus(422); // no subscriber given
        $this->postback($offer, $app, ['amount' => 29, 'order_id' => 'S1', 'customer_ref' => 'sub-77'])
            ->assertOk()->assertJsonPath('data.commission', 2.9);
        // The same subscriber renewing next month must not pay the promoter again.
        $this->postback($offer, $app, ['amount' => 29, 'order_id' => 'S2', 'customer_ref' => 'sub-77'])->assertStatus(422);
        // A different new subscriber does pay.
        $this->postback($offer, $app, ['amount' => 29, 'order_id' => 'S3', 'customer_ref' => 'sub-78'])->assertOk();
    }

    public function test_coming_soon_offer_records_nothing(): void
    {
        [$offer, $app] = $this->makeOffer('coming_soon');

        $this->postback($offer, $app, ['amount' => 20, 'order_id' => 'G1'])->assertStatus(422);
        $this->assertSame(0, $app->fresh()->conversions_count);
    }
}
