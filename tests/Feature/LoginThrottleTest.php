<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * "throttle:N,M" used to share one counter per IP across every route, so a few page-load calls
 * to other throttled endpoints used up the sign-in limit and the first login got "Too Many Attempts".
 */
class LoginThrottleTest extends TestCase
{
    use DatabaseTransactions;

    private function login(string $path = 'web-login')
    {
        return $this->postJson("/api/v1/auth/{$path}", ['email' => 'nobody-'.uniqid().'@example.test', 'password' => 'wrong-password']);
    }

    public function test_calls_to_other_throttled_endpoints_do_not_use_up_login_attempts(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->getJson('/api/v1/public-seo');
        }

        $this->assertNotSame(429, $this->login()->getStatusCode());
    }

    public function test_login_is_still_limited_to_five_tries_a_minute(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->login()->getStatusCode());
        }

        $this->login()->assertStatus(429);
    }

    public function test_the_sign_in_endpoints_share_one_limit(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->login('web-login');
            $this->login('login');
        }

        $this->login('web-login')->assertStatus(429);
    }
}
