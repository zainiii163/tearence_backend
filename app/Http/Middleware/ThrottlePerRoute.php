<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Laravel's "throttle:5,1" builds its counter key from the IP alone, so every such route shared one
 * counter and each route compared that shared total with its own limit. A few page-load calls to other
 * endpoints could then use up the sign-in limit. Give each route its own counter unless the route names
 * a shared one itself, as in "throttle:5,1,auth|". Named limiters (throttle:api) are left as they are.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (func_num_args() === 3 && is_string($maxAttempts) && ! is_numeric($maxAttempts)) {
            return parent::handle($request, $next, $maxAttempts);
        }

        if ($prefix === '' && ($route = $request->route())) {
            $prefix = $request->method().'|'.$route->uri().'|';
        }

        return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix);
    }
}
