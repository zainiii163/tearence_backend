<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class NdaAcceptanceTest extends TestCase
{
    use DatabaseTransactions;

    private function member(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Buyer',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    public function test_guests_cannot_record_or_check_acceptance(): void
    {
        $this->postJson('/api/v1/nda-acceptances', ['advert_type' => 'sponsored', 'advert_id' => 1, 'accepted' => true])->assertUnauthorized();
        $this->getJson('/api/v1/nda-acceptances?advert_type=sponsored&advert_id=1')->assertUnauthorized();
    }

    public function test_member_accepts_once_and_it_is_remembered_per_advert(): void
    {
        $a = $this->member();
        $b = $this->member();
        $q = '/api/v1/nda-acceptances?advert_type=sponsored&advert_id=26';

        $this->getJson($q, $this->auth($a))->assertOk()->assertJsonPath('data.accepted', false);

        $this->postJson('/api/v1/nda-acceptances', ['advert_type' => 'sponsored', 'advert_id' => 26, 'accepted' => true], $this->auth($a))
            ->assertOk()->assertJsonPath('data.accepted', true);
        $this->postJson('/api/v1/nda-acceptances', ['advert_type' => 'sponsored', 'advert_id' => 26, 'accepted' => true], $this->auth($a))->assertOk();

        $this->assertSame(1, \DB::table('nda_acceptances')->where('customer_id', $a->customer_id)->count());
        $this->getJson($q, $this->auth($a))->assertOk()->assertJsonPath('data.accepted', true);
        $this->getJson($q, $this->auth($b))->assertOk()->assertJsonPath('data.accepted', false);
        $this->getJson('/api/v1/nda-acceptances?advert_type=sponsored&advert_id=27', $this->auth($a))->assertJsonPath('data.accepted', false);
    }

    public function test_acceptance_must_be_ticked_and_type_must_be_known(): void
    {
        $a = $this->member();
        $this->postJson('/api/v1/nda-acceptances', ['advert_type' => 'service', 'advert_id' => 5, 'accepted' => false], $this->auth($a))->assertStatus(422);
        $this->postJson('/api/v1/nda-acceptances', ['advert_type' => 'books', 'advert_id' => 5, 'accepted' => true], $this->auth($a))->assertStatus(422);
    }
}
