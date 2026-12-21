<?php

namespace App\Http\Controllers;

use App\Http\Requests\TrackTrafficRequest;
use App\Services\Traffic\TrafficTracker;
use Illuminate\Http\JsonResponse;

/**
 * Public, unauthenticated first-party pageview collection.
 * Rate limited at the route (throttle:60,1).
 */
class TrafficController extends Controller
{
    public function track(TrackTrafficRequest $request, TrafficTracker $tracker): JsonResponse
    {
        $tracker->track($request->validated(), $request);

        // Always accept: bots, excluded paths and duplicates are silently dropped.
        return response()
            ->json(['status' => 'accepted'], 202)
            ->header('Cache-Control', 'no-store, private');
    }
}
