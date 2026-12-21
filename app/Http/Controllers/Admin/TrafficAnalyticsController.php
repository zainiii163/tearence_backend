<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Traffic\TrafficAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Super Admin-only traffic reporting.
 *
 * Authorization is enforced here, explicitly, on the server: the actor must
 * have is_super_admin = true. Admin role/flags alone are not accepted, so this
 * does not depend on the dashboard admin middleware being fixed elsewhere.
 */
class TrafficAnalyticsController extends Controller
{
    public function summary(Request $request, TrafficAnalyticsService $service): JsonResponse
    {
        if ($denied = $this->guard()) {
            return $denied;
        }

        $validated = $request->validate($this->rangeRules());
        $range = $service->resolveRange($validated['range'] ?? '30d', $validated['from'] ?? null, $validated['to'] ?? null);

        return $this->ok($service->summary($range));
    }

    public function pages(Request $request, TrafficAnalyticsService $service): JsonResponse
    {
        if ($denied = $this->guard()) {
            return $denied;
        }

        $validated = $request->validate($this->rangeRules() + [
            'limit' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $range = $service->resolveRange($validated['range'] ?? '30d', $validated['from'] ?? null, $validated['to'] ?? null);

        return $this->ok(['items' => $service->pages($range, (int) ($validated['limit'] ?? 50))]);
    }

    private function rangeRules(): array
    {
        return [
            'range' => ['nullable', 'in:today,7d,30d,custom'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom', 'after_or_equal:from'],
        ];
    }

    private function guard(): ?JsonResponse
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Super Admin access required.',
        ], 403);
    }

    /**
     * A JWT may authenticate on the admin guard (User) or the default API
     * guard (Customer). Accept the request only if one of them is a super admin.
     */
    private function isSuperAdmin(): bool
    {
        foreach (['admin', null] as $guard) {
            try {
                $user = $guard === null ? auth()->user() : auth($guard)->user();
            } catch (\Throwable $e) {
                $user = null;
            }

            if ($user && (bool) $user->is_super_admin) {
                return true;
            }
        }

        return false;
    }

    private function ok(array $data): JsonResponse
    {
        return response()
            ->json(['status' => 'success', 'data' => $data])
            ->header('Cache-Control', 'no-store, private');
    }
}
