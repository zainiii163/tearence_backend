<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Platform\AdminAccessService;
use App\Services\Platform\PlatformAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PlatformAnalyticsController extends Controller
{
    public function summary(Request $request, AdminAccessService $access, PlatformAnalyticsService $service): JsonResponse
    {
        if ($denied = $access->guard('analytics', 'platform-analytics.summary')) {
            return $denied;
        }

        $validated = $request->validate([
            'range' => ['nullable', 'in:today,7d,30d,custom'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom', 'after_or_equal:from'],
            'category' => ['nullable', 'in:accounts,traffic,adverts,content,jobs,marketplace,payments,admin,other'],
            'platform' => ['nullable', 'in:all,website,app'],
        ]);

        $range = $service->resolveRange($validated['range'] ?? '30d', $validated['from'] ?? null, $validated['to'] ?? null);
        $category = $validated['category'] ?? null;
        $platform = $validated['platform'] ?? 'all';

        // The panel refreshes every 60s; a short cache keeps refresh cheap
        // without ever serving a different range or filter combination.
        $cacheKey = 'platform-analytics:w76:'.md5(implode('|', [
            $range['from']->toDateTimeString(),
            $range['to']->toDateTimeString(),
            (string) $category,
            $platform,
        ]));

        $data = Cache::remember($cacheKey, 45, fn () => $service->summary($range, $category, $platform));

        return response()
            ->json(['status' => 'success', 'data' => $data])
            ->header('Cache-Control', 'no-store, private');
    }

    public function activity(Request $request, AdminAccessService $access, PlatformAnalyticsService $service): JsonResponse
    {
        if ($denied = $access->guard('analytics', 'platform-analytics.activity')) {
            return $denied;
        }

        $validated = $request->validate([
            'range' => ['nullable', 'in:today,7d,30d,custom'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom', 'after_or_equal:from'],
            'category' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', 'in:all,website,app'],
            'event_type' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $range = $service->resolveRange($validated['range'] ?? '7d', $validated['from'] ?? null, $validated['to'] ?? null);

        return response()
            ->json([
                'status' => 'success',
                'data' => array_merge(
                    ['range' => ['key' => $range['key'], 'from' => $range['from']->toDateString(), 'to' => $range['to']->toDateString(), 'days' => $range['days']]],
                    $service->activity(
                        $range,
                        $validated['category'] ?? null,
                        $validated['platform'] ?? 'all',
                        $validated['event_type'] ?? null,
                        (int) ($validated['per_page'] ?? 20)
                    )
                ),
            ])
            ->header('Cache-Control', 'no-store, private');
    }
}
