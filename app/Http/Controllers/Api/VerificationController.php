<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\APIController;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Services\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class VerificationController extends APIController
{
    public function __construct(protected VerificationService $verification) {}

    /**
     * Resend email verification OTP for the authenticated user.
     * POST /v1/auth/resend-verification
     */
    public function resendVerificationForUser(Request $request)
    {
        $user = auth('api')->user();
        if (! $user) {
            return $this->errorResponse('Unauthenticated.', Response::HTTP_UNAUTHORIZED);
        }

        $email = strtolower(trim($user->email ?? ''));
        if (! $email) {
            return $this->errorResponse('No email address found for this account.', Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->verification->sendEmailOtp($email);

            return $this->successResponse($result, 'Verification code sent to your email.');
        } catch (\UnexpectedValueException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\Throwable $e) {
            return $this->errorResponse('Failed to send verification email.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Verify email OTP for the authenticated user.
     * POST /v1/auth/verify-email  { code: "123456" }
     */
    public function verifyEmailForUser(Request $request)
    {
        $user = auth('api')->user();
        if (! $user) {
            return $this->errorResponse('Unauthenticated.', Response::HTTP_UNAUTHORIZED);
        }

        $validator = Validator::make($request->all(), [
            'code' => 'required|string|min:4|max:8',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        $email = strtolower(trim($user->email ?? ''));
        if (! $email) {
            return $this->errorResponse('No email address found for this account.', Response::HTTP_BAD_REQUEST);
        }

        $verified = $this->verification->verifyEmailOtp($email, $request->code);

        if (! $verified) {
            return response()->json([
                'success' => false,
                'status' => 'Error',
                'message' => 'Invalid or expired verification code.',
                'data' => null,
            ], Response::HTTP_BAD_REQUEST);
        }

        $verifiedAt = now();

        // Persist on the authenticated Customer (source of truth for JWT / Social Hub)
        $user->email_verified_at = $verifiedAt;
        $user->save();

        // Activate associated business pages
        CustomerBusiness::where('customer_id', $user->customer_id)
            ->where('status', 'pending')
            ->update(['status' => 'active']);

        // Keep linked users row in sync (community_posts FK users.user_id)
        try {
            \App\Models\User::whereRaw('LOWER(email) = ?', [$email])
                ->update(['email_verified_at' => $verifiedAt]);
        } catch (\Throwable $e) {
            // Non-critical
        }

        return response()->json([
            'success' => true,
            'status' => 'Success',
            'message' => 'Email verified successfully.',
            'data' => [
                'verified' => true,
                'email_verified' => true,
                'email_verified_at' => $verifiedAt->toDateTimeString(),
            ],
        ]);
    }

    public function sendEmailOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->verification->sendEmailOtp($request->email);

            return $this->successResponse($result, 'Verification code sent to your email.');
        } catch (\UnexpectedValueException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\Throwable $e) {
            return $this->errorResponse('Failed to send verification email.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function verifyEmailOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
            'code' => 'required|string|min:4|max:8',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        $verified = $this->verification->verifyEmailOtp($request->email, $request->code);

        if (! $verified) {
            return response()->json([
                'success' => false,
                'status' => 'Error',
                'message' => 'Invalid or expired verification code.',
                'data' => null,
            ], Response::HTTP_BAD_REQUEST);
        }

        $email = strtolower(trim($request->email));
        $verifiedAt = now();

        // Case-insensitive match — emails may be stored with mixed case
        $customer = Customer::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($customer) {
            $customer->email_verified_at = $verifiedAt;
            $customer->save();

            CustomerBusiness::where('customer_id', $customer->customer_id)
                ->where('status', 'pending')
                ->update(['status' => 'active']);
        }

        try {
            \App\Models\User::whereRaw('LOWER(email) = ?', [$email])
                ->update(['email_verified_at' => $verifiedAt]);
        } catch (\Throwable $e) {
            // Non-critical
        }

        return response()->json([
            'success' => true,
            'status' => 'Success',
            'message' => 'Email verified successfully. Your business pages are now live.',
            'data' => [
                'verified' => true,
                'email_verified' => true,
                'email_verified_at' => $verifiedAt->toDateTimeString(),
            ],
        ]);
    }

    /**
     * Check verification status for current user.
     * Returns whether email/phone are verified and business status.
     */
    public function verificationStatus(Request $request)
    {
        $user = auth('api')->user();
        if (! $user) {
            return $this->errorResponse('Unauthenticated.', Response::HTTP_UNAUTHORIZED);
        }

        $verification = app(VerificationService::class);
        $email = $user->email;
        $phone = $user->phone ?? null;

        $emailVerified = ! empty($user->email_verified_at) || $verification->isEmailVerified($email);
        $phoneVerified = ! empty($user->phone_verified_at)
            || ($phone ? $verification->isPhoneVerified($phone, $user) : false);

        $businesses = CustomerBusiness::where('customer_id', $user->customer_id)->get(['id', 'business_name', 'slug', 'status']);

        return $this->successResponse([
            'email_verified' => (bool) $emailVerified,
            'phone_verified' => (bool) $phoneVerified,
            'businesses' => $businesses->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->business_name,
                'slug' => $b->slug,
                'status' => $b->status,
                'is_live' => $b->status === 'active',
            ]),
            'can_post' => (bool) $emailVerified,
        ]);
    }

    public function sendPhoneOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|min:8|max:30',
            'country' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->verification->sendPhoneOtp($request->phone, $request->country ?? '');

            return $this->successResponse($result, 'Verification code sent to your phone.');
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\Throwable $e) {
            return $this->errorResponse('Failed to send verification SMS.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function verifyPhoneOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|min:8|max:30',
            'code' => 'required|string|min:4|max:8',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        $verified = $this->verification->verifyPhoneOtp($request->phone, $request->code);

        if (! $verified) {
            return response()->json([
                'success' => false,
                'status' => 'Error',
                'message' => 'Invalid or expired verification code.',
                'data' => null,
            ], Response::HTTP_BAD_REQUEST);
        }

        $this->persistPhoneVerification($request->phone);

        return response()->json([
            'success' => true,
            'status' => 'Success',
            'message' => 'Phone verified successfully.',
            'data' => ['verified' => true],
        ]);
    }

    public function checkCompany(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'company_registration_number' => 'required|string|min:2|max:50',
            'vat_number' => 'nullable|string|max:50',
            'country' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        $result = $this->verification->checkCompany(
            $request->company_registration_number,
            $request->vat_number,
            $request->country ?? ''
        );

        return $this->successResponse($result, $result['message'] ?? 'Company check complete.');
    }

    protected function persistPhoneVerification(string $phone): void
    {
        if (! Schema::hasColumn('customer', 'phone_verified_at')) {
            return;
        }

        $authUser = auth('api')->user();
        if ($authUser) {
            $authUser->phone_verified_at = now();
            if (Schema::hasColumn('customer', 'phone') && empty($authUser->phone)) {
                $authUser->phone = $phone;
            }
            $authUser->save();

            return;
        }

        $normalized = preg_replace('/\D+/', '', $phone);
        if ($normalized === '') {
            return;
        }

        $customer = Customer::query()
            ->whereNotNull('phone')
            ->get(['customer_id', 'phone'])
            ->first(function ($row) use ($normalized) {
                return preg_replace('/\D+/', '', (string) $row->phone) === $normalized;
            });

        if ($customer) {
            $customer->phone_verified_at = now();
            $customer->save();
        }
    }
}
