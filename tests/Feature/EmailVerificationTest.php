<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Services\VerificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    public function test_delivered_code_is_single_use_and_wrong_codes_are_rejected(): void
    {
        Mail::fake();
        config(['verification.expose_otp' => false]);
        $service = app(VerificationService::class);
        $result = $service->sendEmailOtp('verification@example.test');
        $this->assertTrue($result['mail_delivered']);
        $this->assertArrayNotHasKey('dev_code', $result);
        Mail::assertSent(VerificationCodeMail::class);
        $code = Cache::get('verification_otp_email_'.md5('verification@example.test'));
        $this->assertFalse($service->verifyEmailOtp('verification@example.test', 'invalid'));
        $this->assertTrue($service->verifyEmailOtp('verification@example.test', $code));
        $this->assertFalse($service->verifyEmailOtp('verification@example.test', $code));
    }

    public function test_delivery_failure_returns_503_without_a_code_and_allows_retry(): void
    {
        Mail::shouldReceive('to')->twice()->andThrow(new \RuntimeException('554 Outbound sending is disabled'));
        for ($i = 0; $i < 2; $i++) {
            $response = $this->postJson('/api/v1/verification/email/send', ['email' => 'failure@example.test']);
            $response->assertStatus(503)->assertJsonPath('message', 'Email delivery is temporarily unavailable. Please try again later.');
            $this->assertStringNotContainsString('dev_code', $response->getContent());
            $this->assertFalse(Cache::has('verification_otp_email_'.md5('failure@example.test')));
        }
    }

    public function test_production_never_exposes_email_codes(): void
    {
        Mail::fake();
        $this->app->instance('env', 'production');
        config(['verification.expose_otp' => true]);
        $result = app(VerificationService::class)->sendEmailOtp('production@example.test');
        $this->assertArrayNotHasKey('dev_code', $result);
    }

    public function test_expired_codes_are_rejected(): void
    {
        Mail::fake();
        $service = app(VerificationService::class);
        $service->sendEmailOtp('expired@example.test');
        $code = Cache::get('verification_otp_email_'.md5('expired@example.test'));
        $this->travel(11)->minutes();
        $this->assertFalse($service->verifyEmailOtp('expired@example.test', $code));
    }
}
