<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FundingPledge;
use App\Models\FundingProject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Funding profile + escrow (Clive, Oct 2026): projects open by slug, creators'
 * emails stay private, WWA holds paid pledges until an admin releases them.
 */
class FundingEscrowTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(array $attrs = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
            'last_name' => 'Creator',
            'email' => Str::random(8) . '@example.test',
            'password_hash' => bcrypt('secret'),
        ], $attrs));
    }

    private function project(Customer $owner, array $attrs = []): FundingProject
    {
        return FundingProject::forceCreate(array_merge([
            'customer_id' => $owner->customer_id,
            'title' => 'Solar Kiosk',
            'slug' => 'solar-kiosk-' . Str::random(6),
            'project_type' => 'startup',
            'category' => 'technology',
            'description' => str_repeat('A solar powered kiosk for markets. ', 3),
            'problem_solved' => 'Traders have no power to charge card readers.',
            'vision_mission' => 'Clean power for every market stall.',
            'why_matters_now' => 'Card payments are now the norm.',
            'funding_deadline' => now()->addDays(30),
            'funding_goal' => 1000,
            'currency' => 'USD',
            'minimum_contribution' => 10,
            'funding_model' => 'equity',
            'equity_offered_percent' => 10,
            'investor_returns' => '10% of the company in ordinary shares',
            'status' => 'active',
            'is_active' => true,
            'country' => 'United Kingdom',
            'published_at' => now(),
        ], $attrs));
    }

    private function pledge(FundingProject $project, Customer $backer, float $amount, string $status = 'completed'): FundingPledge
    {
        return FundingPledge::forceCreate([
            'customer_id' => $backer->customer_id,
            'funding_project_id' => $project->id,
            'amount' => $amount,
            'currency' => 'USD',
            'status' => $status,
            'escrow_status' => $status === 'completed' ? 'held' : null,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);
    }

    public function test_project_page_opens_by_slug_and_by_id_without_creator_email(): void
    {
        $owner = $this->customer(['email' => 'private-owner@example.test']);
        $project = $this->project($owner);

        $this->getJson('/api/v1/funding/' . $project->slug)
            ->assertOk()
            ->assertJsonPath('data.id', $project->id)
            ->assertJsonPath('data.equity_offered_percent', '10.00')
            ->assertJsonMissingPath('data.customer.email')
            ->assertJsonMissingPath('data.payout_reference');

        $this->getJson('/api/v1/funding/' . $project->id)
            ->assertOk()
            ->assertJsonPath('data.slug', $project->slug);

        $this->assertStringNotContainsString(
            'private-owner@example.test',
            $this->getJson('/api/v1/funding/' . $project->slug)->getContent()
        );
    }

    public function test_hidden_projects_are_not_public(): void
    {
        $project = $this->project($this->customer(), ['is_active' => false, 'status' => 'draft']);

        $this->getJson('/api/v1/funding/' . $project->slug)->assertNotFound();
    }

    public function test_funds_can_only_be_released_once_target_is_reached(): void
    {
        $project = $this->project($this->customer());
        $backer = $this->customer();

        $this->pledge($project, $backer, 400);
        $project->syncFundsStatus();
        $this->assertSame(FundingProject::FUNDS_COLLECTING, $project->fresh()->funds_status);
        $this->assertFalse($project->fresh()->canReleaseFunds());

        $this->pledge($project, $backer, 600);
        $this->pledge($project, $backer, 999, 'pending'); // unpaid, never counts
        $project->fresh()->syncFundsStatus();

        $project = $project->fresh();
        $this->assertSame(FundingProject::FUNDS_TARGET_REACHED, $project->funds_status);
        $this->assertEquals(1000.0, $project->heldAmount());

        $released = $project->releaseFunds('admin@worldwideadverts.com', 'PAYPAL-123');

        $project = $project->fresh();
        $this->assertEquals(1000.0, $released);
        $this->assertSame(FundingProject::FUNDS_RELEASED, $project->funds_status);
        $this->assertSame('PAYPAL-123', $project->payout_reference);
        $this->assertEquals(0.0, $project->heldAmount());
        $this->assertSame(2, $project->pledges()->where('escrow_status', 'released')->count());
        $this->assertFalse($project->canReleaseFunds());
    }

    public function test_refund_marks_held_pledges_refunded_and_closes_campaign(): void
    {
        $project = $this->project($this->customer());
        $this->pledge($project, $this->customer(), 250);

        $amount = $project->refundBackers('admin@worldwideadverts.com', 'Target missed');

        $project = $project->fresh();
        $this->assertEquals(250.0, $amount);
        $this->assertSame(FundingProject::FUNDS_REFUNDED, $project->funds_status);
        $this->assertFalse((bool) $project->is_active);
        $this->assertSame('refunded', $project->pledges()->first()->escrow_status);
    }

    public function test_creator_cannot_mark_own_pledges_as_paid(): void
    {
        $owner = $this->customer();
        $project = $this->project($owner);
        $pledge = $this->pledge($project, $this->customer(), 500, 'pending');

        $token = \Tymon\JWTAuth\Facades\JWTAuth::fromUser($owner);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/v1/funding-pledges/' . $pledge->id . '/status', ['status' => 'completed'])
            ->assertForbidden();

        $this->assertSame('pending', $pledge->fresh()->status);
        $this->assertEquals(0.0, (float) $project->fresh()->current_funded);
    }
}
