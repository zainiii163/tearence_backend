<?php

namespace Tests\Feature;

use App\Models\CategoryMoneyFlow;
use App\Models\Customer;
use App\Models\MarketplaceHold;
use App\Services\CategoryMoneyFlowService;
use App\Services\MarketplaceHoldService;
use App\Services\SellerMarketplaceEarningsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** The seller is paid only after the buyer confirms receipt (or the window passes). */
class MarketplaceHoldTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
            'last_name' => 'User',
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

    /** A paid sale of $20: $2 fee, $18 to seller, held for the buyer. */
    private function heldSale(Customer $buyer, Customer $seller, int $days = 3): MarketplaceHold
    {
        $sourceId = random_int(100000, 999999);
        app(CategoryMoneyFlowService::class)->recordSaleSplit(
            'templates', 20, 2, 18, 'template_purchase', $sourceId, 'pay-'.$sourceId,
            $buyer->customer_id, $seller->customer_id
        );

        return app(MarketplaceHoldService::class)->open(
            'template_purchase', $sourceId, $buyer->customer_id, $seller->customer_id, 18, $days, 'Test item'
        );
    }

    private function sellerEarned(Customer $seller): float
    {
        return (float) app(SellerMarketplaceEarningsService::class)->summary($seller->customer_id)['totals']['earned'];
    }

    public function test_seller_is_not_paid_until_buyer_confirms(): void
    {
        $buyer = $this->customer();
        $seller = $this->customer();
        $hold = $this->heldSale($buyer, $seller);

        $this->assertSame(0.0, $this->sellerEarned($seller));

        $this->postJson("/api/v1/marketplace-holds/{$hold->id}/confirm", [], $this->auth($buyer))->assertOk();

        $this->assertSame(18.0, $this->sellerEarned($seller));
        $this->assertSame('released', $hold->fresh()->status);
    }

    public function test_only_the_buyer_can_confirm(): void
    {
        $buyer = $this->customer();
        $seller = $this->customer();
        $hold = $this->heldSale($buyer, $seller);

        $this->postJson("/api/v1/marketplace-holds/{$hold->id}/confirm", [], $this->auth($seller))->assertNotFound();
        $this->assertSame('held', $hold->fresh()->status);
    }

    public function test_dispute_pauses_the_automatic_release(): void
    {
        $buyer = $this->customer();
        $seller = $this->customer();
        $hold = $this->heldSale($buyer, $seller, -1);

        $this->postJson("/api/v1/marketplace-holds/{$hold->id}/dispute", ['reason' => 'File does not open'], $this->auth($buyer))->assertOk();

        $this->assertSame(0, app(MarketplaceHoldService::class)->releaseDue());
        $this->assertSame(0.0, $this->sellerEarned($seller));
        $this->assertSame('disputed', $hold->fresh()->status);
    }

    public function test_unconfirmed_sale_is_released_after_the_window(): void
    {
        $buyer = $this->customer();
        $seller = $this->customer();
        $this->heldSale($buyer, $seller, -1);

        $this->assertGreaterThanOrEqual(1, app(MarketplaceHoldService::class)->releaseDue());
        $this->assertSame(18.0, $this->sellerEarned($seller));
    }

    public function test_refund_never_pays_the_seller(): void
    {
        $buyer = $this->customer();
        $seller = $this->customer();
        $hold = $this->heldSale($buyer, $seller);

        app(MarketplaceHoldService::class)->refund($hold);

        $this->assertSame(0.0, $this->sellerEarned($seller));
        $this->assertSame(0, CategoryMoneyFlow::where('source_type', 'template_purchase')->where('source_id', (string) $hold->source_id)->where('status', 'completed')->where('bucket', CategoryMoneyFlow::BUCKET_SELLER)->count());
    }
}
