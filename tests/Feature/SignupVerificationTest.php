<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Site Review issues 3 and 6: what a new account keeps from signup. */
class SignupVerificationTest extends TestCase
{
    use DatabaseTransactions;

    private function register(array $extra = [])
    {
        $email = 'signup-'.Str::lower(Str::random(8)).'@example.test';

        return [$email, $this->postJson('/api/v1/auth/register', array_merge([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ], $extra))];
    }

    public function test_email_verified_during_signup_is_saved_on_the_account(): void
    {
        $email = 'verified-'.Str::lower(Str::random(8)).'@example.test';
        // What /verification/email/verify leaves behind for an address with no account yet.
        Cache::put('verification_verified_email_'.md5($email), true, now()->addMinutes(30));

        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => strtoupper($email),
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertSuccessful();

        $this->assertNotNull(Customer::where('email', $email)->value('email_verified_at'));
    }

    public function test_business_signup_without_city_or_country_saves_no_address(): void
    {
        [$email, $res] = $this->register([
            'user_type' => 'business',
            'business_name' => 'Comma Test '.Str::random(5),
            'business_category' => 'services',
        ]);
        $this->assertTrue($res->isSuccessful(), (string) $res->getContent());

        $customerId = Customer::where('email', $email)->value('customer_id');
        $address = CustomerBusiness::where('customer_id', $customerId)->value('business_address');
        $this->assertNotSame(',', trim((string) $address));
        $this->assertEmpty($address);
    }

    public function test_asking_for_a_password_reset_twice_keeps_one_row(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$email] = $this->register();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertSuccessful();
        $first = \Illuminate\Support\Facades\DB::table('password_resets')->where('email', $email)->value('token');
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertSuccessful();

        $rows = \Illuminate\Support\Facades\DB::table('password_resets')->where('email', $email)->get();
        $this->assertCount(1, $rows);
        $this->assertNotSame($first, $rows[0]->token);
    }
}
