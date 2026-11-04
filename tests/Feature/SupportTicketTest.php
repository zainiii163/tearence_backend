<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HelpMessage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Support tickets built on the help messages table. */
class SupportTicketTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Ada',
            'last_name' => 'Owner',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(),
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    public function test_member_raises_ticket_and_sees_admin_reply(): void
    {
        $user = $this->customer();
        $this->postJson('/api/v1/help/messages', ['type' => 'ticket', 'category' => 'kyc', 'subject' => 'Docs', 'message' => 'Help me'], $this->auth($user))
            ->assertStatus(201);

        $ticket = HelpMessage::where('customer_id', $user->customer_id)->firstOrFail();
        $this->assertSame('kyc', $ticket->category);
        $ticket->replies()->create(['sender' => 'admin', 'body' => 'Sent you a link']);

        $this->getJson('/api/v1/help/messages', $this->auth($user))
            ->assertOk()->assertJsonPath('data.0.replies.0.body', 'Sent you a link');
    }

    public function test_member_reply_reopens_and_other_members_are_blocked(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $ticket = HelpMessage::create(['customer_id' => $owner->customer_id, 'type' => 'ticket', 'subject' => 'x', 'message' => 'y', 'status' => 'resolved']);

        $this->postJson("/api/v1/help/messages/{$ticket->id}/reply", ['body' => 'Still broken'], $this->auth($other))->assertStatus(404);

        $this->postJson("/api/v1/help/messages/{$ticket->id}/reply", ['body' => 'Still broken'], $this->auth($owner))->assertStatus(201);
        $this->assertSame('new', $ticket->fresh()->status);
        $this->assertSame(1, $ticket->replies()->where('sender', 'member')->count());
    }
}
