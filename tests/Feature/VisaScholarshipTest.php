<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\VisaScholarship;
use App\Services\VisaScholarshipService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Visas & Scholarships (Clive, Oct 2026): sign-in to view, members' posts need admin approval.
 */
class VisaScholarshipTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Ada',
            'last_name' => 'Member',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
    }

    private function auth(Customer $c): array
    {
        // JWT keeps the previous request's token between test requests (each is a new process in production)
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    public function test_country_spaces_do_not_split_the_country_filter(): void
    {
        $viewer = $this->customer();
        foreach ([' Iceland', 'Iceland ', 'Iceland'] as $i => $country) {
            VisaScholarship::create([
                'kind' => 'visa', 'title' => 'Iceland permit '.$i, 'country' => $country,
                'description' => 'x', 'link_url' => 'https://example.com', 'status' => 'approved',
            ]);
        }

        $res = $this->getJson('/api/v1/visas-scholarships?country=Iceland&per_page=48', $this->auth($viewer))->assertOk();

        $this->assertSame(3, $res->json('country_counts.Iceland'));
        $this->assertSame(['Iceland'], array_values(array_filter($res->json('countries'), fn ($c) => str_contains($c, 'Iceland'))));
    }

    public function test_guests_cannot_view(): void
    {
        $this->getJson('/api/v1/visas-scholarships')->assertUnauthorized();
    }

    public function test_member_post_waits_for_approval_then_shows(): void
    {
        $member = $this->customer();
        $viewer = $this->customer();
        CustomerBusiness::create(['customer_id' => $member->customer_id, 'business_name' => 'Study services', 'business_phone_number' => '123', 'business_address' => 'London', 'business_email' => $member->email, 'slug' => Str::random(12)]);

        $id = $this->postJson('/api/v1/visas-scholarships', [
            'kind' => 'scholarship',
            'title' => 'Chevening Scholarship 2027',
            'country' => 'United Kingdom',
            'description' => 'Fully funded master\'s study in the UK.',
            'link_url' => 'https://www.chevening.org/scholarships/',
            'deadline' => now()->addMonths(2)->toDateString(),
        ], $this->auth($member))
            ->assertCreated()
            ->json('data.id');

        $this->assertSame('pending', VisaScholarship::find($id)->status);
        $this->assertSame([], $this->getJson('/api/v1/visas-scholarships', $this->auth($viewer))->json('data'));
        $this->getJson("/api/v1/visas-scholarships/{$id}", $this->auth($viewer))->assertNotFound();
        // The poster still sees their own pending post
        $this->assertSame('pending', $this->getJson('/api/v1/visas-scholarships/mine', $this->auth($member))->json('data.0.status'));

        app(VisaScholarshipService::class)->approve(VisaScholarship::find($id));

        $list = $this->getJson('/api/v1/visas-scholarships?kind=scholarship', $this->auth($viewer))->assertOk()->json('data');
        $this->assertSame([$id], collect($list)->pluck('id')->all());
        $this->getJson("/api/v1/visas-scholarships/{$id}", $this->auth($viewer))->assertOk();
        $this->assertSame(1, VisaScholarship::find($id)->views_count);
        $this->assertDatabaseHas('customer_notifications', ['customer_id' => $member->customer_id, 'type' => 'visa_scholarship_approved']);
    }

    public function test_personal_members_cannot_submit(): void
    {
        $this->postJson('/api/v1/visas-scholarships', [
            'kind' => 'visa', 'title' => 'Route', 'description' => 'Details',
            'link_url' => 'https://example.com/apply', 'posted_by_admin' => true, 'status' => 'approved',
        ], $this->auth($this->customer()))->assertForbidden();
    }

    public function test_business_submissions_require_a_website(): void
    {
        $member = $this->customer();
        CustomerBusiness::create(['customer_id' => $member->customer_id, 'business_name' => 'Study services', 'business_phone_number' => '123', 'business_address' => 'London', 'business_email' => $member->email, 'slug' => Str::random(12)]);
        $this->postJson('/api/v1/visas-scholarships', [
            'kind' => 'visa', 'title' => 'Visa service', 'description' => 'Details',
        ], $this->auth($member))->assertUnprocessable()->assertJsonValidationErrors('link_url');
    }

    public function test_rejected_post_stays_hidden(): void
    {
        $member = $this->customer();
        $post = VisaScholarship::create([
            'customer_id' => $member->customer_id, 'kind' => 'visa', 'title' => 'Fake visa agent',
            'description' => 'Pay us', 'status' => 'pending',
        ]);

        app(VisaScholarshipService::class)->reject($post, 'Not an official source');

        $this->assertSame([], $this->getJson('/api/v1/visas-scholarships', $this->auth($this->customer()))->json('data'));
        $this->assertSame('Not an official source', $post->fresh()->rejection_reason);
    }
}
