<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Shared site data and files are admin-only; a business can only be changed by its owner (or an admin). */
class AccessControlBatchTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(array $extra = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ], $extra));
    }

    private function admin(): Customer
    {
        return $this->customer(['role' => 'admin']);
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
            'business_name' => 'Owner Ltd',
            'business_phone_number' => '123',
            'business_address' => 'London',
            'business_email' => $owner->email,
            'slug' => Str::random(12),
        ]);
    }

    public static function sharedDataWrites(): array
    {
        return [
            ['putJson', '/api/v1/ad-pricing-plans/999999'],
            ['deleteJson', '/api/v1/ad-pricing-plans/999999'],
            ['postJson', '/api/v1/listing-package'],
            ['putJson', '/api/v1/listing-package/999999'],
            ['deleteJson', '/api/v1/blog/999999'],
            ['deleteJson', '/api/v1/buysell-categories/999999'],
            ['putJson', '/api/v1/job-categories/999999'],
            ['deleteJson', '/api/v1/vehicle-categories/999999'],
            ['deleteJson', '/api/v1/location/999999'],
            ['deleteJson', '/api/v1/authors/999999'],
            ['deleteJson', '/api/v1/upload/anything'],
            ['deleteJson', '/api/v1/banner-upload/file'],
            ['deleteJson', '/api/v1/buysell-upload/file'],
        ];
    }

    /** @dataProvider sharedDataWrites */
    public function test_ordinary_users_cannot_change_shared_data_or_delete_files(string $method, string $url): void
    {
        $this->$method($url, [], $this->auth($this->customer()))->assertForbidden();
    }

    /** @dataProvider sharedDataWrites */
    public function test_guests_are_refused_on_shared_data_routes(string $method, string $url): void
    {
        $this->$method($url, [])->assertUnauthorized();
    }

    public function test_an_admin_gets_past_the_admin_check(): void
    {
        $res = $this->putJson('/api/v1/ad-pricing-plans/999999', ['price' => 5], $this->auth($this->admin()));

        $this->assertSame(404, $res->status()); // reaches the controller: plan not found
    }

    public function test_only_the_owner_can_edit_a_business(): void
    {
        $owner = $this->customer();
        $biz = $this->business($owner);
        $payload = ['business_name' => 'Hijacked', 'business_phone_number' => '1', 'business_address' => 'X', 'business_email' => 'x@example.test'];

        $this->putJson("/api/v1/business/{$biz->id}", $payload, $this->auth($this->customer()))->assertForbidden();
        $this->assertSame('Owner Ltd', $biz->fresh()->business_name);

        $this->putJson("/api/v1/business/{$biz->id}", array_merge($payload, ['business_name' => 'Renamed Ltd']), $this->auth($owner))->assertOk();
        $this->assertSame('Renamed Ltd', $biz->fresh()->business_name);
    }

    public function test_only_the_owner_can_delete_a_business(): void
    {
        $owner = $this->customer();
        $biz = $this->business($owner);

        $this->deleteJson("/api/v1/business/{$biz->id}", [], $this->auth($this->customer()))->assertForbidden();
        $this->assertNotNull(CustomerBusiness::find($biz->id));

        $this->deleteJson("/api/v1/business/{$biz->id}", [], $this->auth($owner))->assertOk();
        $this->assertNull(CustomerBusiness::find($biz->id));
    }
}
