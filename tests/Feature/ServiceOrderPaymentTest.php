<?php

namespace Tests\Feature;

use App\Models\CategoryMoneyFlow;
use App\Models\Customer;
use App\Models\Service;
use App\Models\User;
use App\Services\BusinessFinanceService;
use App\Services\PaymentVerificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Freelance services (Clive, Oct 2026): 10% admin fee, client pays WWA up front,
 * WWA holds the money until the freelancer completes the order, then it is withdrawable.
 */
class ServiceOrderPaymentTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(array $attrs = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
            'last_name' => 'Person',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ], $attrs));
    }

    /** A freelancer: a business customer plus the linked users row that owns services. */
    private function freelancer(): array
    {
        $customer = $this->customer(['user_type' => 'business', 'business_category' => 'services']);
        $user = User::forceCreate([
            'user_uid' => Str::random(12),
            'first_name' => 'Fran',
            'last_name' => 'Lancer',
            'email' => $customer->email,
            'password' => bcrypt('secret'),
        ]);

        return [$customer, $user];
    }

    private function service(User $owner, float $price = 200): Service
    {
        return Service::forceCreate([
            'user_id' => $owner->user_id,
            'category_id' => DB::table('service_categories')->value('id'),
            'title' => 'Logo design',
            'slug' => 'logo-design-'.Str::random(6),
            'description' => 'Three logo concepts and two rounds of changes.',
            'starting_price' => $price,
            'country' => 'United Kingdom',
            'status' => 'active',
        ]);
    }

    private function auth(Customer $customer): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($customer)];
    }

    private function paidOrder(Customer $buyer, Service $service): int
    {
        $orderId = $this->postJson('/api/v1/service-orders', [
            'service_id' => $service->id,
            'requirements' => 'Logo for a bakery',
        ], $this->auth($buyer))->assertCreated()->json('data.id');

        $this->postJson("/api/v1/service-orders/{$orderId}/confirm-payment", [
            'payment_id' => 'pay_'.Str::random(8),
            'payment_method' => 'stripe',
        ], $this->auth($buyer))->assertOk();

        return $orderId;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['commerce.category_fee_percent.services' => 10]);
        $this->mock(PaymentVerificationService::class, function ($mock) {
            $mock->shouldReceive('assertVerifiedPayment')->andReturnUsing(fn ($paymentId) => ['payment_id' => $paymentId]);
        });
    }

    public function test_service_orders_take_a_ten_percent_admin_fee(): void
    {
        [, $sellerUser] = $this->freelancer();
        $service = $this->service($sellerUser, 200);

        $this->postJson('/api/v1/service-orders', ['service_id' => $service->id, 'requirements' => 'Logo'], $this->auth($this->customer()))
            ->assertCreated()
            ->assertJsonPath('data.fee_percent', '10.00')
            ->assertJsonPath('data.platform_fee', '20.00')
            ->assertJsonPath('data.seller_amount', '180.00');
    }

    public function test_payment_is_held_until_the_freelancer_completes_the_order(): void
    {
        [$seller, $sellerUser] = $this->freelancer();
        $buyer = $this->customer();
        $orderId = $this->paidOrder($buyer, $this->service($sellerUser));

        $this->assertSame('held', CategoryMoneyFlow::where('source_type', 'service_order')->where('source_id', (string) $orderId)->where('bucket', CategoryMoneyFlow::BUCKET_SELLER)->value('status'));

        // The freelancer sees the order (seller_id is users.user_id, the login is a customer)
        $this->getJson('/api/v1/service-orders/seller', $this->auth($seller))
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $orderId);

        $this->getJson('/api/v1/seller/earnings', $this->auth($seller))
            ->assertOk()
            ->assertJsonPath('data.totals.held', 180)
            ->assertJsonPath('data.totals.available', 0);

        // The client cannot accept their own order; the freelancer can
        $this->postJson("/api/v1/service-orders/{$orderId}/accept", [], $this->auth($buyer))->assertForbidden();
        $this->postJson("/api/v1/service-orders/{$orderId}/accept", [], $this->auth($seller))->assertOk()->assertJsonPath('data.status', 'in_progress');
        // Marking delivered does not pay the freelancer: the buyer has to confirm
        $this->postJson("/api/v1/service-orders/{$orderId}/complete", [], $this->auth($seller))->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->getJson('/api/v1/seller/earnings', $this->auth($seller))->assertJsonPath('data.totals.held', 180);
        $this->postJson("/api/v1/service-orders/{$orderId}/confirm-delivery", [], $this->auth($seller))->assertForbidden();
        $this->postJson("/api/v1/service-orders/{$orderId}/confirm-delivery", [], $this->auth($buyer))->assertOk()->assertJsonPath('data.status', 'completed');

        $this->getJson('/api/v1/seller/earnings', $this->auth($seller))
            ->assertJsonPath('data.totals.held', 0)
            ->assertJsonPath('data.totals.available', 180);

        $this->getJson('/api/v1/service-orders/stats', $this->auth($seller))
            ->assertJsonPath('data.gross_sales', 200)
            ->assertJsonPath('data.platform_fees', 20)
            ->assertJsonPath('data.total_earnings', 180);

        $finance = app(BusinessFinanceService::class)->forCustomer($seller->fresh())->build('services', 'all_time');
        $metrics = collect($finance['metrics'])->keyBy('key');
        $this->assertEquals(180, $metrics['earnings']['value']);
        $this->assertEquals(20, $metrics['fees']['value']);
        $this->assertEquals(180, $finance['summary']['income']);
    }

    public function test_local_price_is_shown_but_the_buyer_is_charged_the_usd_price(): void
    {
        [, $sellerUser] = $this->freelancer();
        $service = $this->service($sellerUser, 15000);
        $service->forceFill(['currency' => 'PHP', 'starting_price_usd' => 260])->save();

        $this->postJson('/api/v1/service-orders', ['service_id' => $service->id, 'requirements' => 'Grow my page'], $this->auth($this->customer()))
            ->assertCreated()
            ->assertJsonPath('data.total_price', '260.00')
            ->assertJsonPath('data.local_price', '15000.00')
            ->assertJsonPath('data.local_currency', 'PHP')
            ->assertJsonPath('data.platform_fee', '26.00')
            ->assertJsonPath('data.seller_amount', '234.00');
    }

    public function test_non_usd_service_without_a_usd_price_cannot_be_ordered(): void
    {
        [, $sellerUser] = $this->freelancer();
        $service = $this->service($sellerUser, 15000);
        $service->forceFill(['currency' => 'PHP'])->save();

        $this->postJson('/api/v1/service-orders', ['service_id' => $service->id, 'requirements' => 'Grow my page'], $this->auth($this->customer()))
            ->assertStatus(400);
    }

    public function test_delivered_orders_are_released_after_the_review_window(): void
    {
        [$seller, $sellerUser] = $this->freelancer();
        $buyer = $this->customer();
        $orderId = $this->paidOrder($buyer, $this->service($sellerUser));
        $this->postJson("/api/v1/service-orders/{$orderId}/accept", [], $this->auth($seller))->assertOk();
        $this->postJson("/api/v1/service-orders/{$orderId}/complete", [], $this->auth($seller))->assertOk();

        $this->artisan('service-orders:release-delivered')->assertSuccessful();
        $this->getJson("/api/v1/service-orders/{$orderId}", $this->auth($buyer))->assertOk()->assertJsonPath('data.status', 'in_progress');

        DB::table('service_orders')->where('id', $orderId)->update(['delivered_at' => now()->subDays(4)]);
        $this->artisan('service-orders:release-delivered')->assertSuccessful();
        $this->getJson("/api/v1/service-orders/{$orderId}", $this->auth($buyer))->assertJsonPath('data.status', 'completed');
        $this->getJson('/api/v1/seller/earnings', $this->auth($seller))->assertJsonPath('data.totals.available', 180);
    }

    public function test_rejected_paid_order_releases_nothing_to_the_freelancer(): void
    {
        [$seller, $sellerUser] = $this->freelancer();
        $orderId = $this->paidOrder($this->customer(), $this->service($sellerUser));

        $this->postJson("/api/v1/service-orders/{$orderId}/reject", ['seller_notes' => 'Fully booked this month'], $this->auth($seller))
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(0, CategoryMoneyFlow::where('source_type', 'service_order')->where('source_id', (string) $orderId)->where('status', '!=', 'refunded')->count());
        $this->getJson('/api/v1/seller/earnings', $this->auth($seller))
            ->assertJsonPath('data.totals.held', 0)
            ->assertJsonPath('data.totals.available', 0);
    }

    public function test_order_list_only_shows_the_callers_own_orders(): void
    {
        [, $sellerUser] = $this->freelancer();
        $this->paidOrder($this->customer(), $this->service($sellerUser));

        $this->getJson('/api/v1/service-orders', $this->auth($this->customer()))
            ->assertOk()
            ->assertJsonCount(0, 'data.data');
    }
}
