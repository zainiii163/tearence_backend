<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Real HTTP workflows (in-process), asserting the created business rows.
 * These are not browser E2E and not seeded-count comparisons.
 */
class W76BusinessWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('wwa_qa_w1', DB::connection()->getDatabaseName(), 'Isolated QA database required');
    }

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'W76', 'last_name' => 'Workflow',
            'email' => Str::uuid().'@example.test', 'password_hash' => bcrypt(Str::random(24)),
            'email_verified_at' => now(),
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    public function test_business_posting_creates_a_row(): void
    {
        $owner = $this->customer();
        $response = $this->postJson('/api/v1/business', [
            'business_name' => 'W76 QA Business',
            'business_phone_number' => '+441234567890',
            'business_address' => '1 Test Street',
            'business_email' => 'w76-business@example.test',
            'business_description' => 'QA workflow',
            'city' => 'London',
            'country' => 'United Kingdom',
        ], $this->auth($owner));

        $response->assertCreated();
        $this->assertDatabaseHas('customer_business', [
            'customer_id' => $owner->customer_id,
            'business_name' => 'W76 QA Business',
        ]);
    }

    public function test_vehicle_enquiry_endpoint_creates_an_enquiry_row(): void
    {
        // Minimal reference fixtures; DatabaseTransactions rolls them back.
        $categories = DB::table('vehicle_categories')->value('id')
            ?? DB::table('vehicle_categories')->insertGetId(['name' => 'W76', 'slug' => 'w76-'.Str::random(6)]);
        $makes = DB::table('vehicle_makes')->value('id')
            ?? DB::table('vehicle_makes')->insertGetId(['name' => 'W76', 'slug' => 'w76-'.Str::random(6)]);
        $models = DB::table('vehicle_models')->value('id')
            ?? DB::table('vehicle_models')->insertGetId(['make_id' => $makes, 'name' => 'W76', 'slug' => 'w76-'.Str::random(6)]);
        $owner = $this->customer();
        $enquirer = $this->customer();
        $vehicleId = DB::table('vehicles')->insertGetId([
            'category_id' => $categories, 'make_id' => $makes, 'model_id' => $models,
            'title' => 'W76 QA Vehicle', 'year' => 2025, 'country' => 'United Kingdom',
            'city' => 'London', 'user_id' => $owner->customer_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->postJson("/api/v1/vehicles/{$vehicleId}/enquiry", [
            'name' => 'W76 Enquirer', 'email' => 'w76-enquiry@example.test', 'message' => 'Is this available?',
        ], $this->auth($enquirer));
        $this->assertSame(201, $response->status(), $response->getContent());

        $this->assertDatabaseHas('vehicle_enquiries', [
            'vehicle_id' => $vehicleId, 'email' => 'w76-enquiry@example.test',
        ]);
    }

    public function test_job_application_endpoint_creates_an_application_row(): void
    {
        $category = DB::table('job_categories')->value('id')
            ?? DB::table('job_categories')->insertGetId(['name' => 'W76', 'slug' => 'w76-'.Str::random(6)]);
        $employer = $this->customer();
        $applicant = $this->customer();
        $job = Job::forceCreate([
            'user_id' => $employer->customer_id, 'category_id' => $category,
            'title' => 'W76 Vacancy', 'slug' => 'w76-vacancy-'.Str::random(8),
            'description' => 'QA vacancy', 'company_name' => 'W76 QA',
            'application_email' => 'jobs@example.test', 'work_type' => 'full_time',
            'experience_level' => 'mid', 'country' => 'UK', 'city' => 'London',
            'is_active' => true, 'status' => 'active',
        ]);

        $this->postJson("/api/v1/jobs/{$job->id}/apply", [
            'contact_email' => $applicant->email,
        ], $this->auth($applicant))->assertCreated();

        $this->assertDatabaseHas('job_applications', [
            'job_id' => $job->id, 'user_id' => $applicant->customer_id,
        ]);
    }
}
