<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Business team (Clive, Oct 2026): invite signed-up WWA members as marketing / social media
 * team members with a job title such as Brand Manager or Instagram Manager.
 */
class BusinessTeamRolesTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(string $name = 'Ada'): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => $name,
            'last_name' => 'Member',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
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
        return CustomerBusiness::forceCreate([
            'customer_id' => $owner->customer_id,
            'business_name' => 'ZZ Team Test Ltd',
            'business_phone_number' => '000',
            'business_address' => 'Test street',
            'business_email' => 'biz-'.Str::random(5).'@example.test',
            'slug' => 'zz-team-'.Str::random(6),
            'status' => 'active',
        ]);
    }

    public function test_members_endpoint_lists_the_marketing_and_social_media_titles(): void
    {
        $owner = $this->customer();
        $biz = $this->business($owner);

        $catalog = collect($this->getJson("/api/v1/business/{$biz->id}/members", $this->auth($owner))
            ->assertOk()->json('data.team_catalog'));

        $this->assertSame(['marketing', 'social_media', 'operations'], $catalog->pluck('value')->all());
        $social = collect($catalog->firstWhere('value', 'social_media')['titles'])->pluck('value')->all();
        foreach (['instagram_manager', 'twitter_manager', 'linkedin_manager', 'reddit_manager', 'facebook_manager', 'youtube_manager'] as $t) {
            $this->assertContains($t, $social);
        }
        $marketing = collect($catalog->firstWhere('value', 'marketing')['titles'])->pluck('value')->all();
        $this->assertContains('brand_manager', $marketing);
        $this->assertContains('email_marketing_manager', $marketing);
    }

    public function test_owner_adds_a_signed_up_member_with_a_job_title(): void
    {
        $owner = $this->customer();
        $biz = $this->business($owner);
        $helper = $this->customer('Iris');

        $this->postJson("/api/v1/business/{$biz->id}/members", [
            'email' => $helper->email,
            'job_title' => 'instagram_manager',
        ], $this->auth($owner))->assertCreated();

        $this->assertDatabaseHas('staff_management', [
            'entity_id' => $biz->id,
            'staff_customer_id' => $helper->customer_id,
            'job_title' => 'instagram_manager',
            'team' => 'social_media',
            'role' => 'editor',
        ]);

        $members = $this->getJson("/api/v1/business/{$biz->id}/members", $this->auth($owner))->json('data.members');
        $this->assertSame('Instagram Manager', $members[0]['job_title_label']);
    }

    public function test_people_without_a_wwa_account_cannot_be_invited(): void
    {
        $owner = $this->customer();
        $biz = $this->business($owner);

        $this->postJson("/api/v1/business/{$biz->id}/members", [
            'email' => 'nobody-'.Str::random(5).'@example.test',
            'job_title' => 'brand_manager',
        ], $this->auth($owner))->assertNotFound()->assertJsonPath('message', fn ($m) => str_contains($m, 'sign up first'));
    }

    public function test_unknown_job_title_is_rejected_and_titles_can_be_changed(): void
    {
        $owner = $this->customer();
        $biz = $this->business($owner);
        $helper = $this->customer('Leo');

        $this->postJson("/api/v1/business/{$biz->id}/members", ['email' => $helper->email, 'job_title' => 'wizard'], $this->auth($owner))
            ->assertStatus(400);

        $this->postJson("/api/v1/business/{$biz->id}/members", ['email' => $helper->email, 'job_title' => 'brand_manager'], $this->auth($owner))
            ->assertCreated();
        $staffId = \App\Models\StaffManagement::where('staff_customer_id', $helper->customer_id)->value('staff_id');

        $this->putJson("/api/v1/business/{$biz->id}/members/{$staffId}", ['job_title' => 'linkedin_manager'], $this->auth($owner))->assertOk();
        $this->assertDatabaseHas('staff_management', ['staff_id' => $staffId, 'job_title' => 'linkedin_manager', 'team' => 'social_media']);
    }
}
