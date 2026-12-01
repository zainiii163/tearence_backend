<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Job;
use App\Models\JobApplication;
use App\Models\JobSeeker;
use App\Services\PaymentVerificationService;
use App\Support\PaidAdvertOrder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class DashboardWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private function member(): Customer
    {
        return Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'QA', 'last_name' => 'Member', 'email' => Str::random(12).'@example.test', 'password_hash' => bcrypt('secret')]);
    }

    private function headers(Customer $customer): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($customer)];
    }

    private function invoice(Customer $customer, string $status = 'issued'): int
    {
        return DB::table('dashboard_invoices')->insertGetId(['customer_id' => $customer->customer_id, 'number' => 'QA-'.Str::random(15), 'issuer_name' => 'QA Ltd', 'recipient_name' => '<script>bad</script>', 'currency' => 'USD', 'items' => json_encode([['description' => 'Service', 'quantity' => 1, 'unit_price' => 10]]), 'total' => 10, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function application(Customer $employer, Customer $applicant): JobApplication
    {
        $job = Job::forceCreate(['user_id' => $employer->customer_id, 'category_id' => DB::table('job_categories')->value('id'), 'title' => 'QA Vacancy', 'slug' => 'qa-'.Str::random(15), 'description' => 'QA', 'company_name' => 'QA Ltd', 'application_email' => 'qa@example.test', 'work_type' => 'full_time', 'experience_level' => 'mid', 'country' => 'UK', 'city' => 'London']);

        return JobApplication::forceCreate(['job_id' => $job->id, 'user_id' => $applicant->customer_id, 'contact_email' => $applicant->email, 'status' => 'submitted']);
    }

    public function test_invoice_totals_are_calculated_on_server(): void
    {
        $customer = $this->member();
        $this->postJson('/api/v1/dashboard/finance/invoices', ['issuer_name' => 'QA Ltd', 'recipient_name' => 'Client', 'currency' => 'usd', 'total' => 1, 'customer_id' => 1, 'items' => [['description' => 'Service', 'quantity' => 3, 'unit_price' => 10.25]]], $this->headers($customer))->assertCreated()->assertJsonPath('data.total', '30.75')->assertJsonPath('data.customer_id', $customer->customer_id)->assertJsonPath('data.currency', 'USD');
    }

    public function test_other_account_cannot_download_invoice(): void
    {
        $id = $this->invoice($this->member());
        $this->get('/api/v1/dashboard/finance/documents/invoices/'.$id, $this->headers($this->member()))->assertNotFound();
    }

    public function test_unpaid_invoice_has_no_receipt(): void
    {
        $customer = $this->member();
        $id = $this->invoice($customer);
        $this->getJson('/api/v1/dashboard/finance/documents/invoices/'.$id.'?receipt=1', $this->headers($customer))->assertStatus(422);
    }

    public function test_document_escapes_recipient_html(): void
    {
        $customer = $this->member();
        $id = $this->invoice($customer);
        $result = $this->get('/api/v1/dashboard/finance/documents/invoices/'.$id, $this->headers($customer))->assertOk();
        $this->assertStringContainsString('&lt;script&gt;bad&lt;/script&gt;', $result->getContent());
        $this->assertStringNotContainsString('<script>bad</script>', $result->getContent());
    }

    public function test_csv_contains_all_invoices_and_neutralises_formulas(): void
    {
        $customer = $this->member();
        for ($i = 0; $i < 25; $i++) {
            $this->invoice($customer);
        }
        DB::table('dashboard_invoices')->where('customer_id', $customer->customer_id)->update(['recipient_name' => '=DANGEROUS()']);
        $this->invoice($this->member());
        $response = $this->get('/api/v1/dashboard/finance/export?kind=invoices', $this->headers($customer))->assertOk();
        $csv = $response->streamedContent();
        $this->assertSame(26, count(explode("\n", trim($csv))));
        $this->assertStringContainsString("'=DANGEROUS()", $csv);
    }

    public function test_employer_can_schedule_interview_and_send_response(): void
    {
        $employer = $this->member();
        $application = $this->application($employer, $this->member());
        $date = now()->addDays(2)->toIso8601String();
        $this->putJson('/api/v1/jobs/applications/'.$application->id.'/status', ['status' => 'interview_scheduled', 'interview_date' => $date, 'interview_type' => 'video', 'next_steps' => 'Bring portfolio', 'employer_notes' => 'Please join us'], $this->headers($employer))->assertOk()->assertJsonPath('data.next_steps', 'Bring portfolio')->assertJsonPath('data.interview_type', 'video');
        $this->assertNotNull($application->fresh()->interview_date);
    }

    public function test_stranger_cannot_read_application_documents(): void
    {
        $application = $this->application($this->member(), $this->member());
        $this->getJson('/api/v1/jobs/applications/'.$application->id.'/documents', $this->headers($this->member()))->assertForbidden();
    }

    public function test_applicant_can_share_a_private_document(): void
    {
        Storage::fake('local');
        $applicant = $this->member();
        $application = $this->application($this->member(), $applicant);
        $this->postJson('/api/v1/jobs/applications/'.$application->id.'/documents', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('portfolio.txt', 'QA document')], $this->headers($applicant))->assertCreated();
        $row = DB::table('job_application_documents')->where('application_id', $application->id)->first();
        $this->assertStringStartsWith('private/job-applications/', $row->path);
        Storage::disk('local')->assertExists($row->path);
    }

    public function test_fake_payment_does_not_activate_seeker_promotion(): void
    {
        $customer = $this->member();
        $profile = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'QA', 'country' => 'UK', 'city' => 'London']);
        $id = DB::table('job_seeker_promotions')->insertGetId(['customer_id' => $customer->customer_id, 'job_seeker_id' => $profile->id, 'tier' => 'featured', 'amount' => 20, 'currency' => 'USD', 'duration_days' => 15, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->mock(PaymentVerificationService::class)->shouldReceive('assertVerifiedPayment')->once()->andThrow(new \RuntimeException('Invalid payment reference.'));
        $this->postJson('/api/v1/jobs/seeker-promotions/'.$id.'/pay', ['payment_id' => 'fake'], $this->headers($customer))->assertStatus(422);
        $this->assertSame('pending', DB::table('job_seeker_promotions')->where('id', $id)->value('status'));
        $this->assertFalse((bool) $profile->fresh()->is_featured);
    }

    public function test_paid_order_places_older_active_paid_profiles_before_new_free_profiles(): void
    {
        $customer = $this->member();
        $free = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'Free', 'country' => 'UK', 'city' => 'London', 'created_at' => now()]);
        $paid = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'Paid', 'country' => 'UK', 'city' => 'London', 'is_featured' => true, 'featured_until' => now()->addDay(), 'created_at' => now()->subDay()]);
        $expired = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'Expired', 'country' => 'UK', 'city' => 'London', 'is_featured' => true, 'featured_until' => now()->subDay(), 'created_at' => now()->addMinute()]);
        $rows = PaidAdvertOrder::apply(JobSeeker::whereIn('id', [$free->id, $paid->id, $expired->id])->latest())->paginate(1);
        $this->assertSame($paid->id, $rows->first()->id);
    }

    public function test_profile_edits_cannot_set_platform_promotion_flags(): void
    {
        $customer = $this->member();
        $profile = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'QA', 'country' => 'UK', 'city' => 'London']);
        $this->putJson('/api/v1/jobs/seekers/'.$profile->id, ['title' => 'Updated title', 'is_sponsored' => true, 'is_promoted' => true, 'promotion_type' => 'sponsored', 'sponsored_until' => now()->addYear()->toIso8601String()], $this->headers($customer))->assertOk();
        $this->assertSame('Updated title', $profile->fresh()->title);
        $this->assertFalse((bool) $profile->fresh()->is_sponsored);
        $this->assertFalse((bool) $profile->fresh()->is_promoted);
    }

    public function test_verified_payment_activates_the_actual_seeker_profile_once(): void
    {
        $customer = $this->member();
        $profile = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'QA', 'country' => 'UK', 'city' => 'London']);
        $id = DB::table('job_seeker_promotions')->insertGetId(['customer_id' => $customer->customer_id, 'job_seeker_id' => $profile->id, 'tier' => 'featured', 'amount' => 20, 'currency' => 'USD', 'duration_days' => 15, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->mock(PaymentVerificationService::class)->shouldReceive('assertVerifiedPayment')->twice()->with('verified-qa-reference', 20.0, 'USD', 'seeker_promotion', $id, $customer->customer_id)->andReturn(['payment_id' => 'verified-qa-reference', 'provider' => 'paypal']);
        $headers = $this->headers($customer);
        $this->postJson('/api/v1/jobs/seeker-promotions/'.$id.'/pay', ['payment_id' => 'verified-qa-reference'], $headers)->assertOk();
        $firstExpiry = $profile->fresh()->featured_until->toIso8601String();
        $this->travel(1)->minutes();
        $this->postJson('/api/v1/jobs/seeker-promotions/'.$id.'/pay', ['payment_id' => 'verified-qa-reference'], $headers)->assertOk();
        $this->assertTrue($profile->fresh()->is_featured);
        $this->assertSame($firstExpiry, $profile->fresh()->featured_until->toIso8601String());
        $this->travelBack();
    }

    public function test_legacy_cv_is_copied_verified_and_referenced_privately(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $customer = $this->member();
        $profile = JobSeeker::forceCreate(['user_id' => $customer->customer_id, 'title' => 'QA', 'country' => 'UK', 'city' => 'London', 'cv_file' => 'jobs/cv-files/qa.pdf']);
        Storage::disk('public')->put('jobs/cv-files/qa.pdf', 'private QA CV');
        $this->artisan('jobs:protect-cvs', ['--apply' => true])->assertSuccessful();
        $this->assertStringStartsWith('private/job-cvs/'.$customer->customer_id.'/', $profile->fresh()->cv_file);
        $this->assertSame('private QA CV', Storage::disk('local')->get($profile->fresh()->cv_file));
        Storage::disk('public')->assertMissing('jobs/cv-files/qa.pdf');
    }
    public function test_storage_url_cannot_bypass_private_cv_ownership(): void
    {
        $applicant = $this->member();
        $application = $this->application($this->member(), $applicant);
        $job = $application->job;
        $application->delete();
        $job->forceFill(['is_active' => true, 'status' => 'active', 'expires_at' => now()->addDay()])->save();
        $this->postJson('/api/v1/jobs/'.$job->id.'/apply', ['contact_email' => $applicant->email, 'cv_file' => 'https://api.worldwideadverts.info/storage/private/job-cvs/another-user/cv.pdf'], $this->headers($applicant))->assertStatus(422)->assertJsonPath('message', 'Invalid CV file.');
    }

    public function test_promoted_advert_inventory_accepts_pagination_for_authenticated_owner(): void
    {
        $this->getJson('/api/v1/promoted-adverts/my-adverts?per_page=1', $this->headers($this->member()))->assertOk()->assertJsonPath('data.per_page', 1)->assertJsonPath('data.total', 0)->assertJsonPath('data.data', []);
    }

}
