<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Customer-facing KYC (marketplace users). Signup is free; KYC after first post.
 */
class CustomerKycController extends Controller
{
    public function postCount(Request $request): JsonResponse
    {
        /** @var Customer $user */
        $user = auth()->user();
        $count = (int) ($user->posts_count ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'post_count' => $count,
                'kyc_required' => $count >= 1,
            ],
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        /** @var Customer $user */
        $user = auth()->user();
        $status = Schema::hasColumn('customer', 'kyc_status')
            ? ($user->kyc_status ?? 'not_verified')
            : 'disabled';

        $isBusiness = $this->isBusinessAccount($user);
        $deadline = $user->business_kyc_deadline_at ?? null;
        // Whole days left, rounded up: on signup day a 90-day deadline shows 90, not 89.
        $daysLeft = $deadline
            ? max(0, (int) ceil(now()->diffInMinutes(\Illuminate\Support\Carbon::parse($deadline), false) / 1440))
            : null;
        $idVerified = in_array($status, ['verified', 'disabled'], true);

        // One answer for every screen (Site Review issues 3 and 7): the same rules the
        // posting check and the business deadline job use.
        $businessKycRequired = $isBusiness && ! $idVerified && $status !== 'pending'
            && ($deadline !== null || ! empty($user->business_kyc_reverted_at));
        $postsLeft = \App\Services\PostingGuard::postsRemaining($user);
        $postingNeedsId = ! \App\Services\PostingGuard::isTrusted($user) && $postsLeft === 0;

        return response()->json([
            'success' => true,
            'data' => [
                'status' => $status,
                'kyc_status' => $status,
                'verified_at' => $user->kyc_verified_at ?? null,
                'rejection_reason' => $user->kyc_rejection_reason ?? null,
                'is_business' => $isBusiness,
                'business_deadline_at' => $deadline,
                'business_days_left' => $daysLeft,
                'business_reverted' => ! empty($user->business_kyc_reverted_at),
                'business_kyc_required' => $businessKycRequired,
                'documents_uploaded' => collect(is_array($user->kyc_documents) ? $user->kyc_documents : [])
                    ->except('verification_type')->keys()->values(),
                'post_count' => (int) ($user->posts_count ?? 0),
                // Posts left this week or month (null = no limit, e.g. staff).
                'posts_left' => $postsLeft,
                'posting_needs_id' => $postingNeedsId,
                'kyc_required' => $businessKycRequired || $postingNeedsId,
            ],
        ]);
    }

    public function submit(Request $request): JsonResponse
    {
        if (! Schema::hasColumn('customer', 'kyc_status')) {
            return response()->json([
                'success' => false,
                'message' => 'KYC is not enabled on this environment yet.',
            ], 503);
        }

        $validated = $request->validate([
            'verification_type' => 'nullable|string|max:64',
            'id_front' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'id_back' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'passport' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'proof_of_address' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'selfie' => 'nullable|file|mimes:jpg,jpeg,png|max:5120',
            'business_registration' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        /** @var Customer $user */
        $user = auth()->user();
        $docs = is_array($user->kyc_documents) ? $user->kyc_documents : [];
        $docs['verification_type'] = $validated['verification_type'] ?? ($docs['verification_type'] ?? null);

        foreach (['id_front', 'id_back', 'passport', 'proof_of_address', 'selfie', 'business_registration'] as $field) {
            if ($request->hasFile($field)) {
                $path = $request->file($field)->storeAs(
                    'kyc_documents/'.$user->customer_id,
                    Str::uuid().'.'.$request->file($field)->getClientOriginalExtension(),
                    'local' // private: ID and registration documents are never publicly readable
                );
                $docs[$field] = $path;
            }
        }

        if ($this->isBusinessAccount($user)) {
            $hasId = ! empty($docs['id_front']) || ! empty($docs['passport']);
            if (! $hasId || empty($docs['business_registration'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Business verification needs the owner ID (or passport) and the business registration document.',
                ], 422);
            }
        }

        $user->kyc_documents = $docs;
        $user->kyc_status = 'pending';
        $user->kyc_rejection_reason = null;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'KYC submitted for review.',
            'data' => [
                'status' => 'pending',
                'verification_type' => $docs['verification_type'] ?? null,
            ],
        ]);
    }

    private function isBusinessAccount(Customer $user): bool
    {
        return ($user->user_type ?? 'basic') === 'business'
            || ! empty($user->business_kyc_deadline_at);
    }
}
