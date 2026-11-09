<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the JSON answer of a public GET endpoint for a short time, so a busy page does not
 * start Laravel and hit the database for every visitor. Signed-in requests are never cached.
 * Usage: ->middleware('cache.public:300') (seconds).
 */
class CachePublicResponse
{
    public function handle(Request $request, Closure $next, int $seconds = 120): Response
    {
        if (! $request->isMethod('GET') || $request->headers->has('Authorization') || $request->cookies->count() > 0) {
            return $next($request);
        }

        $key = 'public_response:'.md5($request->fullUrl());
        $headers = ['Cache-Control' => 'public, max-age='.$seconds];

        $hit = Cache::get($key);
        if (is_string($hit)) {
            return response($hit, 200, $headers + ['Content-Type' => 'application/json', 'X-Cache' => 'HIT']);
        }

        $response = $next($request);
        if ($response->getStatusCode() === 200 && str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            Cache::put($key, $response->getContent(), $seconds);
            $response->headers->add($headers + ['X-Cache' => 'MISS']);
        }

        return $response;
    }
}
