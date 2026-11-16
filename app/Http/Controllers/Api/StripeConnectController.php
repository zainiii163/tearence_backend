<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StripeClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Providers connect a Stripe Express account so WWA can pay out their earnings.
 */
class StripeConnectController extends Controller
{
    public function status(StripeClient $stripe): JsonResponse
    {
        $customer = Auth::user();
        $accountId = (string) ($customer->stripe_account_id ?? '');

        if ($accountId === '') {
            return response()->json(['success' => true, 'data' => ['connected' => false, 'payouts_enabled' => false]]);
        }

        try {
            $account = $stripe->retrieveAccount($accountId);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Could not check your Stripe account right now.'], 502);
        }

        $enabled = (bool) ($account['payouts_enabled'] ?? false);
        if ($enabled !== (bool) $customer->stripe_payouts_enabled) {
            $customer->forceFill(['stripe_payouts_enabled' => $enabled])->save();
        }

        return response()->json(['success' => true, 'data' => [
            'connected' => true,
            'payouts_enabled' => $enabled,
            'details_submitted' => (bool) ($account['details_submitted'] ?? false),
        ]]);
    }

    /** Create the Express account if needed and return Stripe's hosted onboarding link. */
    public function onboard(Request $request, StripeClient $stripe): JsonResponse
    {
        if (! $stripe->configured()) {
            return response()->json(['success' => false, 'message' => 'Stripe payouts are not available yet.'], 503);
        }

        $customer = Auth::user();
        $frontend = rtrim((string) env('FRONTEND_URL', 'https://worldwideadverts.info'), '/');

        try {
            $accountId = (string) ($customer->stripe_account_id ?? '');
            if ($accountId === '') {
                $account = $stripe->createConnectAccount([
                    'type' => 'express',
                    'email' => $customer->email,
                    'capabilities' => ['transfers' => ['requested' => 'true']],
                    'metadata' => ['wwa_customer_id' => (string) $customer->getKey()],
                ]);
                $accountId = (string) $account['id'];
                $customer->forceFill(['stripe_account_id' => $accountId])->save();
            }

            $link = $stripe->createAccountLink([
                'account' => $accountId,
                'type' => 'account_onboarding',
                'refresh_url' => $frontend.'/dashboard?stripe_connect=retry',
                'return_url' => $frontend.'/dashboard?stripe_connect=done',
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Stripe could not start the setup: '.$e->getMessage()], 502);
        }

        return response()->json(['success' => true, 'data' => ['url' => $link['url'] ?? null]]);
    }
}
