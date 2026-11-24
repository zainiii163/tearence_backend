<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\SubscriptionPlan;
use App\Services\PaymentVerificationService;
use App\Services\SubscriptionMembershipService;
use App\Services\UserAdvertInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Dashboard memberships (Clive, Oct 2026): Basic / Standard / Premium, monthly or yearly.
 * Only reachable from the signed-in dashboard; see SubscriptionMembershipService.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        protected PaymentVerificationService $paymentVerification,
        protected SubscriptionMembershipService $membership,
    ) {}

    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function plans(): JsonResponse
    {
        $this->customer();
        $plans = SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->get()
            ->map(fn ($p) => $this->membership->formatPlan($p))->values();

        return response()->json(['success' => true, 'plans' => $plans]);
    }

    public function status(): JsonResponse
    {
        $sub = $this->membership->activeFor($this->customer()->customer_id);

        return response()->json([
            'success' => true,
            'active' => (bool) $sub,
            'subscription' => $this->membership->format($sub),
            'features' => $this->membership->features($sub),
        ]);
    }

    public function purchase(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer'],
            'billing_cycle' => ['required', Rule::in(SubscriptionMembershipService::CYCLES)],
            'payment_id' => ['required', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'max:30'],
        ]);

        $customer = $this->customer();
        $plan = SubscriptionPlan::query()->where('is_active', true)->find($data['plan_id']);
        if (! $plan) {
            return response()->json(['success' => false, 'message' => 'This plan is not available.'], 422);
        }

        $amount = $this->membership->priceFor($plan, $data['billing_cycle']);
        try {
            $verified = $this->paymentVerification->assertVerifiedPayment(
                $data['payment_id'],
                $amount,
                $plan->currency ?: 'USD',
                'subscription',
                $plan->id.':'.$data['billing_cycle'],
                (int) $customer->customer_id,
            );
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        // The webhook may already have activated this payment: never add a second period for it
        [$sub] = $this->membership->applyVerifiedPayment($customer, $plan, $data['billing_cycle'], [
            'payment_id' => $verified['payment_id'] ?? $data['payment_id'],
            'payment_method' => $data['payment_method'] ?? ($verified['provider'] ?? 'paypal'),
        ]);

        return response()->json([
            'success' => true,
            'message' => "You are now on {$plan->name}. Your adverts allowance for this month is ready.",
            'subscription' => $this->membership->format($sub),
        ]);
    }

    /** Stop renewing; access and this month's allowance continue until the paid period ends. */
    public function cancel(): JsonResponse
    {
        $sub = $this->membership->activeFor($this->customer()->customer_id);
        if (! $sub || $sub->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'No active membership to cancel.'], 404);
        }
        $sub->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Membership cancelled. You keep your benefits until '.$sub->expires_at->format('j M Y').'.',
            'subscription' => $this->membership->format($sub->fresh('plan')),
        ]);
    }

    /**
     * Public: up to N live adverts for a member's business page (Premium-style "4 ads on their page").
     * Empty when the owner has no active membership.
     */
    public function businessPageAdverts(string $businessId, UserAdvertInventoryService $inventory): JsonResponse
    {
        $business = CustomerBusiness::query()
            ->where(fn ($q) => ctype_digit($businessId) ? $q->where('id', $businessId)->orWhere('slug', $businessId) : $q->where('slug', $businessId))
            ->first();
        $owner = $business ? Customer::find($business->customer_id) : null;
        $sub = $owner ? $this->membership->activeFor((int) $owner->customer_id) : null;
        $slots = $this->membership->features($sub)['business_page_ads'];

        if (! $owner || $slots < 1) {
            return response()->json(['success' => true, 'data' => [], 'slots' => 0]);
        }

        $items = $inventory->forCustomer($owner)->all()
            ->where('state', 'active')
            ->filter(fn ($r) => $r['view_path'])
            ->sortByDesc('created_at')
            ->take($slots)
            ->map(fn ($r) => [
                'key' => $r['key'],
                'title' => $r['title'],
                'type_label' => $r['type_label'],
                'image' => $r['image'],
                'price' => $r['price'],
                'currency' => $r['currency'],
                'view_path' => $r['view_path'],
            ])->values();

        return response()->json(['success' => true, 'data' => $items, 'slots' => $slots]);
    }
}
