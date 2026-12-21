<?php

namespace App\Services\Platform;

use App\Support\AdminIdentity;
use Illuminate\Http\JsonResponse;

/**
 * Capability gate + audit trail for sensitive admin workspaces.
 * Every invocation is recorded as an `admin_access` event.
 */
class AdminAccessService
{
    public function __construct(private PlatformActivityLogger $logger)
    {
    }

    public function actor(): ?object
    {
        return AdminIdentity::resolve();
    }

    /**
     * @param  string  $capability  super|analytics|sensitive
     */
    public function guard(string $capability, string $endpoint, array $context = []): ?JsonResponse
    {
        $actor = $this->actor();

        $allowed = match ($capability) {
            'super' => AdminIdentity::isSuperAdmin($actor),
            'analytics' => AdminIdentity::canViewAnalytics($actor),
            'sensitive' => AdminIdentity::canViewSensitiveLogs($actor),
            default => false,
        };

        // Audit the access attempt, whether granted or denied.
        $this->logger->record('admin_access', [
            'actor' => $actor,
            'source' => 'admin',
            'http_status' => $allowed ? 200 : 403,
            'error_code' => $allowed ? null : 'forbidden',
            'error_summary' => $allowed ? null : 'Admin capability denied: '.$capability,
            'metadata' => array_merge($context, [
                'endpoint' => $endpoint,
                'capability' => $capability,
            ]),
        ]);

        if ($allowed) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Access denied for this admin capability.',
        ], 403);
    }
}
