<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;

/**
 * Business-only API routes (Site Review issue 2): the server checks the account type
 * instead of trusting what the website shows. Staff accounts are let through.
 */
class EnsureBusinessAccount
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth('api')->user();

        if (! $user instanceof Customer) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if ($user->isBusinessAccount() || (bool) ($user->is_super_admin ?? false)) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'status' => 'Error',
            'message' => 'This is only available to business accounts.',
            'code' => 'BUSINESS_ACCOUNT_REQUIRED',
        ], 403);
    }
}
