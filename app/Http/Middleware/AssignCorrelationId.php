<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a correlation id to every API request/response so a customer support
 * report can be matched to activity rows and server logs.
 */
class AssignCorrelationId
{
    public const ATTRIBUTE = 'correlation_id';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('analytics_platform', \App\Support\AnalyticsAttribution::platform($request));
        $incoming = (string) $request->header('X-Correlation-ID', '');
        $correlationId = preg_match('/^[A-Za-z0-9_.:-]{8,64}$/', $incoming)
            ? $incoming
            : (string) Str::uuid();

        $request->attributes->set(self::ATTRIBUTE, $correlationId);

        $response = $next($request);
        $response->headers->set('X-Correlation-ID', $correlationId);

        return $response;
    }
}
