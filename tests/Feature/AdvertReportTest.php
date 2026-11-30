<?php

namespace Tests\Feature;

use App\Models\AdvertReport;
use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AdvertReportTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_guest_reports_from_all_six_detail_types_are_persisted(): void
    {
        foreach (['vehicle', 'property', 'job', 'book', 'service', 'buy-sell'] as $type) {
            $response = $this->postJson('/api/v1/reports/submit', [
                'advert_id' => '42', 'advert_type' => $type, 'advert_slug' => 'qa-'.$type,
                'reason' => 'fraud', 'description' => 'Regression fixture only.',
                'reporter_email' => '', 'advert_code' => 'ADV-QA-'.$type, 'severity' => 'critical',
            ])->assertCreated()->assertJsonPath('success', true);
            $report = AdvertReport::findOrFail($response->json('data.report_id'));
            $this->assertSame('42', $report->advert_id);
            $this->assertSame($type, $report->advert_type);
            $this->assertSame('pending', $report->status);
            $this->assertNull($report->reporter_id);
            $this->assertNull($report->reporter_email);
        }
        Mail::assertNothingSent();
    }

    public function test_slug_only_reports_and_validation_contract(): void
    {
        $this->postJson('/api/v1/reports/submit', ['advert_slug' => 'qa-slug', 'reason' => 'expired'])
            ->assertCreated()->assertJsonPath('success', true);
        $this->postJson('/api/v1/reports/submit', ['reason' => 'fraud'])->assertUnprocessable();
        $this->postJson('/api/v1/reports/submit', ['advert_id' => '42'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/reports/submit', ['advert_id' => '42', 'reason' => 'spam', 'reporter_email' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('reporter_email');
        $this->postJson('/api/v1/reports/submit', ['advert_id' => '42', 'reason' => 'spam', 'description' => str_repeat('x', 2001)])
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->assertSame(1, AdvertReport::where('advert_slug', 'qa-slug')->count());
    }

    public function test_invalid_optional_token_does_not_block_guest_reports(): void
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer invalid-token'])->postJson('/api/v1/reports/submit', [
            'advert_slug' => 'qa-guest', 'reason' => 'spam', 'reporter_email' => 'reporter@example.test',
        ])->assertCreated();
        $report = AdvertReport::findOrFail($response->json('data.report_id'));
        $this->assertNull($report->reporter_id);
        $this->assertSame('reporter@example.test', $report->reporter_email);
    }

    public function test_optional_bearer_token_attributes_report_to_customer(): void
    {
        $customer = Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'QA', 'last_name' => 'Reporter',
            'email' => Str::random(12).'@example.test', 'password_hash' => bcrypt('dummy-password'),
        ]);
        $token = JWTAuth::fromUser($customer);
        $this->app['auth']->forgetGuards();
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/reports/submit', [
            'advert_id' => '42', 'advert_type' => 'vehicle', 'reason' => 'spam',
        ])->assertCreated();
        $report = AdvertReport::findOrFail($response->json('data.report_id'));
        $this->assertSame((string) $customer->customer_id, (string) $report->reporter_id);
        $this->assertSame($customer->email, $report->reporter_email);
        Mail::assertNothingSent();
    }
}
