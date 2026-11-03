<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Models\DeveloperApiKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs the request in as the key's owner so the normal member endpoints
 * (adverts, Social Hub posts, templates) work unchanged for developer apps.
 * Accepts "X-Api-Key: wwa_live_..." or "Authorization: Bearer wwa_live_...".
 */
class AuthenticateDeveloperKey
{
    public function handle(Request $request, Closure $next)
    {
        $plain = (string) ($request->header('X-Api-Key') ?: $request->bearerToken());
        $key = $plain !== '' ? DeveloperApiKey::findActive($plain) : null;
        $customer = $key ? Customer::find($key->customer_id) : null;

        if (! $customer) {
            return response()->json([
                'success' => false,
                'message' => 'Missing or invalid API key. Create one on the Developer page.',
                'code' => 'INVALID_API_KEY',
            ], 401);
        }

        if (! empty($customer->is_restricted)) {
            return response()->json([
                'success' => false,
                'message' => 'Your account has been restricted. Please contact support.',
                'code' => 'ACCOUNT_RESTRICTED',
            ], 403);
        }

        Auth::shouldUse('api');
        auth('api')->setUser($customer);

        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('developer_api_key_id', $key->id);

        return $next($request);
    }
}
