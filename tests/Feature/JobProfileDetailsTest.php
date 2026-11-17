<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Job seeker profile details, vacancy details and the company page link. */
class JobProfileDetailsTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Owner',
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

    public function test_seeker_profile_saves_languages_qualifications_and_locations(): void
    {
        $c = $this->customer();
        $res = $this->withHeaders($this->auth($c))->postJson('/api/v1/jobs/seekers', [
            'title' => 'Registered nurse', 'country' => 'UK', 'city' => 'Leeds',
            'qualifications' => 'BSc Nursing, NMC registered',
            'preferred_work_locations' => 'Leeds, Manchester, remote',
            'languages_spoken' => 'English, Urdu',
            'languages_written' => 'English',
            'preferred_work_type' => 'part_time',
        ]);
        $res->assertStatus(201);
        $this->assertDatabaseHas('job_seekers', [
            'user_id' => $c->customer_id,
            'languages_spoken' => 'English, Urdu',
            'languages_written' => 'English',
            'preferred_work_locations' => 'Leeds, Manchester, remote',
        ]);
    }

    public function test_vacancy_saves_details_and_links_to_company_page(): void
    {
        $c = $this->customer();
        $catId = \DB::table('job_categories')->value('id');
        if (! $catId) {
            $this->markTestSkipped('No job category in the local database.');
        }
        \DB::table('customer_business')->insert([
            'customer_id' => $c->customer_id, 'slug' => 'acme-'.Str::random(5),
            'business_name' => 'Acme Ltd', 'business_phone_number' => '1', 'business_address' => 'x', 'business_email' => 'a@acme.test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $job = \App\Models\Job::forceCreate(array_filter([
            'user_id' => $c->customer_id, 'job_category_id' => $catId,
            'category_id' => \Schema::hasColumn('jobs', 'category_id') ? $catId : null,
            'title' => 'Care assistant', 'slug' => 'care-'.Str::random(6),
            'description' => 'Looking after residents.', 'company_name' => 'Acme Ltd',
            'country' => 'UK', 'city' => 'Leeds', 'work_type' => 'part_time', 'experience_level' => 'entry',
            'is_active' => 1, 'status' => 'active', 'application_email' => 'a@acme.test',
            'qualifications' => 'NVQ level 2', 'preferred_language' => 'English',
            'work_mode' => 'hybrid', 'salary_range' => '10-12',
        ], fn ($v) => $v !== null));
        $id = $job->id;

        $show = $this->getJson('/api/v1/jobs/public/'.$id);
        $show->assertOk()
            ->assertJsonPath('data.work_mode', 'hybrid')
            ->assertJsonPath('data.preferred_language', 'English')
            ->assertJsonPath('data.qualifications', 'NVQ level 2')
            ->assertJsonPath('data.company_page.name', 'Acme Ltd');
    }

    public function test_job_links_to_the_page_named_as_the_company_when_the_owner_has_several_pages(): void
    {
        $c = $this->customer();
        $catId = \DB::table('job_categories')->value('id');
        if (! $catId) {
            $this->markTestSkipped('No job category in the local database.');
        }
        foreach (['Earlier Page Ltd', 'Studio Games Ltd'] as $name) {
            \DB::table('customer_business')->insert([
                'customer_id' => $c->customer_id, 'slug' => Str::slug($name).'-'.Str::random(5),
                'business_name' => $name, 'business_phone_number' => '1', 'business_address' => 'x', 'business_email' => 'a@x.test', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $job = \App\Models\Job::forceCreate(array_filter([
            'user_id' => $c->customer_id, 'job_category_id' => $catId,
            'category_id' => \Schema::hasColumn('jobs', 'category_id') ? $catId : null,
            'title' => 'QA tester', 'slug' => 'qa-'.Str::random(6),
            'description' => 'Test games.', 'company_name' => 'Studio Games Ltd',
            'country' => 'UK', 'city' => 'Leeds', 'work_type' => 'full_time', 'experience_level' => 'entry',
            'is_active' => 1, 'status' => 'active', 'application_email' => 'a@x.test',
        ], fn ($v) => $v !== null));

        $this->getJson('/api/v1/jobs/public/'.$job->id)
            ->assertOk()
            ->assertJsonPath('data.company_page.name', 'Studio Games Ltd');
    }
}
