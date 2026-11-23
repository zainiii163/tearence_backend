<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Job;
use App\Models\JobApplication;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Employers see only applications to their own vacancies; applicants see only their own. */
class JobApplicationAccessTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
            'last_name' => 'User',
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

    private function job(Customer $employer): Job
    {
        $categoryId = DB::table('job_categories')->value('id');
        if (! $categoryId) {
            $this->markTestSkipped('No job category on this database.');
        }

        return Job::forceCreate([
            'user_id' => $employer->customer_id, 'category_id' => $categoryId,
            'title' => 'Vacancy '.Str::random(4), 'slug' => 'vacancy-'.Str::random(10),
            'description' => 'Test vacancy', 'company_name' => 'Test Co', 'application_email' => 'jobs@example.test',
            'work_type' => 'full_time', 'experience_level' => 'mid', 'country' => 'UK', 'city' => 'London',
        ]);
    }

    private function apply(Job $job, Customer $applicant): JobApplication
    {
        return JobApplication::forceCreate([
            'job_id' => $job->id, 'user_id' => $applicant->customer_id,
            'contact_email' => $applicant->email, 'status' => 'pending',
        ]);
    }

    /** One authenticated request per test (the test harness keeps the first login between requests). */
    public static function whoCanOpen(): array
    {
        return [['employer', 200], ['applicant', 200], ['other_employer', 403], ['stranger', 403]];
    }

    /** @dataProvider whoCanOpen */
    public function test_who_can_open_an_application(string $who, int $status): void
    {
        $people = ['employer' => $this->customer(), 'other_employer' => $this->customer(), 'applicant' => $this->customer(), 'stranger' => $this->customer()];
        $application = $this->apply($this->job($people['employer']), $people['applicant']);

        $this->getJson("/api/v1/jobs/applications/{$application->id}", $this->auth($people[$who]))->assertStatus($status);
    }

    public function test_employer_list_shows_only_applications_to_their_own_vacancies(): void
    {
        [$empA, $empB, $appl] = [$this->customer(), $this->customer(), $this->customer()];
        $mine = $this->apply($this->job($empA), $appl);
        $theirs = $this->apply($this->job($empB), $this->customer());

        $ids = collect($this->getJson('/api/v1/jobs/applications', $this->auth($empA))->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));
    }

    public static function whoCanChangeStatus(): array
    {
        return [['employer', 200], ['applicant', 403], ['other_employer', 403]];
    }

    /** @dataProvider whoCanChangeStatus */
    public function test_only_the_employer_can_change_the_status(string $who, int $status): void
    {
        $people = ['employer' => $this->customer(), 'other_employer' => $this->customer(), 'applicant' => $this->customer()];
        $application = $this->apply($this->job($people['employer']), $people['applicant']);

        $this->putJson("/api/v1/jobs/applications/{$application->id}/status", ['status' => 'shortlisted'], $this->auth($people[$who]))->assertStatus($status);
    }

    public function test_employer_does_not_receive_the_applicants_private_account_data(): void
    {
        [$employer, $applicant] = [$this->customer(), $this->customer()];
        $application = $this->apply($this->job($employer), $applicant);

        $user = $this->getJson("/api/v1/jobs/applications/{$application->id}", $this->auth($employer))->assertOk()->json('data.user');

        $this->assertSame($applicant->customer_id, $user['customer_id']);
        foreach (['email', 'ip_address', 'ip_latlng', 'crypto_wallet_address', 'stripe_account_id', 'access_token', 'birthday', 'kyc_documents', 'address_street'] as $private) {
            $this->assertArrayNotHasKey($private, $user, "{$private} must not be sent to the employer");
        }
    }
}
