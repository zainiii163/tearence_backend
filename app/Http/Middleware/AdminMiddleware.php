<?php

namespace App\Http\Middleware;

use App\Support\AdminIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Canonical resolution across the admin (User JWT) and default
        // (Customer JWT) guards. The JWT `prv` claim binds a token to its
        // subject model, so this cannot cross-authenticate identities.
        $user = AdminIdentity::resolve();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated'
            ], 401);
        }

        // Check if user has admin role using the User model's isAdmin method
        if ($user->isAdmin()) {
            return $next($request);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Access denied. Admin privileges required.'
        ], 403);
    }
}
