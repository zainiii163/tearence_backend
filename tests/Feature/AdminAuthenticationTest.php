<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_regular_user_is_rejected_from_admin_login(): void
    {
        $user = User::forceCreate([
            'user_uid' => Str::random(13),
            'first_name' => 'Regular',
            'last_name' => 'User',
            'email' => 'regular-admin-test@example.test',
            'password' => bcrypt('secret123'),
            'role' => 'user',
            'is_admin' => false,
            'is_super_admin' => false,
        ]);

        $this->postJson('/api/v1/auth/login-admin', [
            'email' => $user->email,
            'password' => 'secret123',
        ])->assertForbidden();
    }

    public function test_authorized_admin_can_login(): void
    {
        $user = User::forceCreate([
            'user_uid' => Str::random(13),
            'first_name' => 'Authorized',
            'last_name' => 'Admin',
            'email' => 'authorized-admin-test@example.test',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
            'is_admin' => true,
            'is_super_admin' => true,
        ]);

        $this->postJson('/api/v1/auth/login-admin', [
            'email' => $user->email,
            'password' => 'secret123',
        ])->assertOk()->assertJsonStructure(['status', 'data' => ['access_token']]);
    }
}
