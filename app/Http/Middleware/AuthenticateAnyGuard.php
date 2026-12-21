<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * JWT authentication across the two supported identity guards:
 * `admin` (users table) and `api` (customer table).
 *
 * The JWT `prv` claim is sha1(subject model class), so a token issued for one
 * identity type cannot authenticate as the other. The resolved actor is also
 * placed on the default guard for downstream middleware/controllers.
 */
class AuthenticateAnyGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            return $this->unauthenticated();
        }

        $user = \App\Support\BoundJwtIdentity::resolve($request);
        if ($user) {
            auth()->setUser($user);
            $request->setUserResolver(fn () => $user);

            return $next($request);
        }

        return $this->unauthenticated();
    }

    private function unauthenticated(): Response
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Unauthenticated',
        ], 401);
    }
}
