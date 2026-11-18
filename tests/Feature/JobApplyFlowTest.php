<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Applying for a vacancy with a CV and a short description, and the company page job list. */
class JobApplyFlowTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(string $first): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => $first, 'last_name' => 'Test',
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

    public function test_user_applies_with_cv_and_description_and_company_page_lists_the_job(): void
    {
        $catId = \DB::table('job_categories')->value('id');
        if (! $catId) {
            $this->markTestSkipped('No job category in the local database.');
        }
        $employer = $this->customer('Employer');
        $name = 'Apply Co '.Str::random(5);
        \DB::table('customer_business')->insert([
            'customer_id' => $employer->customer_id, 'slug' => 'apply-co-'.Str::random(5),
            'business_name' => $name, 'business_phone_number' => '1', 'business_address' => 'x',
            'business_email' => 'a@x.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $job = \App\Models\Job::forceCreate(array_filter([
            'user_id' => $employer->customer_id, 'job_category_id' => $catId,
            'category_id' => \Schema::hasColumn('jobs', 'category_id') ? $catId : null,
            'title' => 'Driver', 'slug' => 'driver-'.Str::random(6), 'description' => 'Deliver goods.',
            'company_name' => $name, 'country' => 'UK', 'city' => 'Leeds', 'work_type' => 'full_time',
            'experience_level' => 'entry', 'is_active' => 1, 'status' => 'active',
            'application_email' => 'a@x.test',
        ], fn ($v) => $v !== null));

        // Company page lists the real job with a slug, flagged so the page can link to the apply form
        $business = \DB::table('customer_business')->where('business_name', $name)->first();
        $page = $this->getJson('/api/v1/business/'.$business->id)->assertOk();
        $careers = collect($page->json('data.careers') ?? $page->json('careers') ?? []);
        $row = $careers->firstWhere('id', $job->id);
        $this->assertNotNull($row, 'job missing from company careers');
        $this->assertTrue($row['is_job']);
        $this->assertSame($job->slug, $row['slug']);

        // A different user applies by slug
        $seeker = $this->customer('Seeker');
        $payload = [
            'full_name' => 'Sam Seeker', 'contact_email' => 'sam@example.test',
            'cover_letter' => 'I have five years of driving experience.',
            'cv_file' => 'uploads/cv/sam.pdf',
        ];
        $headers = $this->auth($seeker);
        $this->withHeaders($headers)->postJson('/api/v1/jobs/'.$job->slug.'/apply', $payload)
            ->assertStatus(201);
        $this->assertDatabaseHas('job_applications', [
            'user_id' => $seeker->customer_id, 'cv_file' => 'uploads/cv/sam.pdf',
        ]);

        // Second attempt is refused
        $this->withHeaders($headers)->postJson('/api/v1/jobs/'.$job->slug.'/apply', $payload)
            ->assertStatus(422);

        // Guests cannot apply
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/jobs/'.$job->slug.'/apply', $payload)->assertStatus(401);
    }
}
