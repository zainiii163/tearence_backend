<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AffiliateMembership;
use App\Models\Customer;
use App\Services\AffiliateMembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Join the WWA affiliate programme from the dashboard (social media pages, audience), then WWA approves.
 */
class AffiliateMembershipController extends Controller
{
    public function __construct(private AffiliateMembershipService $memberships) {}

    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function show(): JsonResponse
    {
        $membership = AffiliateMembership::where('customer_id', $this->customer()->customer_id)->first();

        return response()->json(['success' => true, 'data' => $membership]);
    }

    public function store(Request $request): JsonResponse
    {
        $customer = $this->customer();

        $data = $request->validate([
            'social_media_links' => ['required', 'array', 'min:1', 'max:15'],
            'social_media_links.*.platform' => ['required', 'string', 'max:50'],
            'social_media_links.*.url' => ['required', 'url', 'max:500'],
            'social_media_links.*.followers' => ['nullable', 'integer', 'min:0'],
            'audience_description' => ['required', 'string', 'min:10', 'max:3000'],
            'promotion_methods' => ['nullable', 'array', 'max:10'],
            'promotion_methods.*' => ['string', 'max:60'],
            'website_url' => ['nullable', 'url', 'max:500'],
            'estimated_monthly_audience' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'country' => ['nullable', 'string', 'max:100'],
        ], [
            'social_media_links.required' => 'Add at least one social media page, group or channel you will promote on.',
            'social_media_links.*.url.url' => 'Each social media link must be a full URL starting with https://',
        ]);

        $membership = AffiliateMembership::firstOrNew(['customer_id' => $customer->customer_id]);

        if ($membership->exists && $membership->isApproved()) {
            // Approved members can keep their links up to date without re-review.
            $membership->fill($data)->save();

            return response()->json(['success' => true, 'message' => 'Affiliate details updated', 'data' => $membership]);
        }

        if ($membership->exists && $membership->status === AffiliateMembership::STATUS_SUSPENDED) {
            return response()->json(['success' => false, 'message' => 'Your affiliate account is suspended. Please contact support.'], 403);
        }

        $membership->fill($data + [
            'status' => AffiliateMembership::STATUS_PENDING,
            'rejection_reason' => null,
            'submitted_at' => now(),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Thanks — your affiliate application is being reviewed',
            'data' => $membership,
        ], 201);
    }
}
