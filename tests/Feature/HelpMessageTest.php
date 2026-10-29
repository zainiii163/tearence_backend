<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class HelpMessageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guests_cannot_send_messages(): void
    {
        $this->postJson('/api/v1/help/messages', [])->assertUnauthorized();
    }

    public function test_message_is_stored_for_the_authenticated_customer(): void
    {
        $member = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'Help', 'last_name' => 'Member', 'email' => Str::random(10).'@example.test', 'password_hash' => bcrypt('secret')]);
        $this->postJson('/api/v1/help/messages', ['type' => 'suggestion', 'subject' => 'Improve search', 'message' => 'Please add country filters.', 'customer_id' => 999, 'status' => 'resolved'], ['Authorization' => 'Bearer '.JWTAuth::fromUser($member)])->assertCreated();
        $this->assertDatabaseHas('help_messages', ['customer_id' => $member->customer_id, 'subject' => 'Improve search', 'status' => 'new']);
        $this->assertFalse(\App\Filament\Resources\HelpMessageResource::canViewAny());
    }

    public function test_only_superadmins_can_open_the_board(): void
    {
        $this->actingAs(new \App\Models\User(['is_super_admin' => false]), 'admin-web');
        $this->assertFalse(\App\Filament\Resources\HelpMessageResource::canViewAny());
        $this->actingAs(new \App\Models\User(['is_super_admin' => true]), 'admin-web');
        $this->assertTrue(\App\Filament\Resources\HelpMessageResource::canViewAny());
    }

    public function test_invalid_message_is_rejected(): void
    {
        $member = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'Help', 'last_name' => 'Member', 'email' => Str::random(10).'@example.test', 'password_hash' => bcrypt('secret')]);
        $this->postJson('/api/v1/help/messages', ['type' => 'other', 'subject' => '', 'message' => ''], ['Authorization' => 'Bearer '.JWTAuth::fromUser($member)])->assertUnprocessable()->assertJsonValidationErrors(['type', 'subject', 'message']);
    }
}
