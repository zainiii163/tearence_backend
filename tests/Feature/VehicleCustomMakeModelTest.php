<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Vehicle;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** A make or model that is not in the lists can be typed in ("Other"). */
class VehicleCustomMakeModelTest extends TestCase
{
    use DatabaseTransactions;

    private function postVehicle(array $extra): \Illuminate\Testing\TestResponse
    {
        $user = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Car', 'last_name' => 'Seller',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'), 'email_verified_at' => now(),
        ]);
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        $base = [
            'category_id' => \DB::table('vehicle_categories')->value('id'),
            'title' => 'Test car', 'advert_type' => 'sale', 'condition' => 'used', 'year' => 2018,
            'price' => 5000, 'price_type' => 'fixed', 'country' => 'United Kingdom', 'city' => 'London',
            'main_image' => 'vehicles/test.jpg', 'fuel_type' => 'diesel', 'transmission' => 'manual',
            'body_type' => 'suv', 'seats' => 7,
        ];

        return $this->postJson('/api/v1/vehicles', $base + $extra, ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)]);
    }

    public function test_typed_make_and_model_are_saved_with_the_other_make(): void
    {
        $other = VehicleMake::where('slug', 'other')->firstOrFail();
        $response = $this->postVehicle(['make_id' => $other->id, 'custom_make' => 'Tata', 'custom_model' => 'Safari']);

        $response->assertStatus(201);
        $vehicle = Vehicle::where('title', 'Test car')->latest('id')->firstOrFail();
        $this->assertSame('Tata', $vehicle->custom_make);
        $this->assertSame('Safari', $vehicle->custom_model);
        $this->assertSame('Other', VehicleModel::find($vehicle->model_id)->name);
        $this->assertSame(7, (int) $vehicle->seats);
        $this->assertStringContainsString('Tata Safari', $vehicle->full_name);
    }

    public function test_listed_make_with_a_typed_model_uses_an_other_model(): void
    {
        $make = VehicleMake::where('slug', '!=', 'other')->firstOrFail();
        $this->postVehicle(['make_id' => $make->id, 'custom_model' => 'Rare Edition'])->assertStatus(201);

        $vehicle = Vehicle::where('title', 'Test car')->latest('id')->firstOrFail();
        $this->assertSame($make->id, (int) $vehicle->make_id);
        $this->assertSame('Rare Edition', $vehicle->custom_model);
    }
}
