<?php

namespace App\Support;

use Throwable;

/**
 * Canonical admin identity resolution.
 *
 * A JWT is bound to its subject model by the `prv` claim, so resolving the
 * admin (User) guard and the default (Customer) guard cannot cross-authenticate
 * one identity as the other. No email, id or role exception is applied here.
 */
class AdminIdentity
{
    public static function resolve(): ?object
    {
        // Cache only a positive result, per request object: never leak an
        // identity between requests and never cache a pre-auth null.
        $request = null;
        try {
            $request = request();
        } catch (Throwable $e) {
            $request = null;
        }

        if ($request && $request->attributes->has('resolved_admin_identity')) {
            return $request->attributes->get('resolved_admin_identity');
        }

        if ($request && $request->bearerToken()) {
            return BoundJwtIdentity::resolve($request);
        }

        $actor = null;

        // Canonical JWT guards: admin = users table, api = customer table.
        foreach (['admin', 'api'] as $guard) {
            try {
                $candidate = auth($guard)->user();
            } catch (Throwable $e) {
                $candidate = null;
            }

            if ($candidate) {
                $actor = $candidate;
                break;
            }
        }

        if (! $actor) {
            // jwt.any may have already resolved the actor onto the default guard.
            try {
                $actor = auth()->user();
            } catch (Throwable $e) {
                $actor = null;
            }
        }

        // Filament's existing Super Admin panel uses the session-backed
        // admin-web guard rather than a JWT. Reuse that authenticated identity
        // for native Filament analytics pages; API requests still require the
        // JWT middleware before reaching this resolver.
        if (! $actor) {
            try {
                $actor = auth('admin-web')->user();
            } catch (Throwable $e) {
                $actor = null;
            }
        }

        if ($actor && $request) {
            $request->attributes->set('resolved_admin_identity', $actor);
        }

        return $actor;
    }

    public static function isSuperAdmin(?object $actor): bool
    {
        return $actor !== null && (bool) ($actor->is_super_admin ?? false);
    }

    public static function canViewAnalytics(?object $actor): bool
    {
        if (! $actor) {
            return false;
        }

        return self::isSuperAdmin($actor)
            || (bool) ($actor->can_view_analytics ?? false)
            || (bool) ($actor->can_manage_dashboard ?? false);
    }

    /**
     * Customer rows are never accepted here: only a users-table administrator
     * with the explicit security-log permission (or a super admin) may read
     * customer activity.
     */
    public static function canViewSensitiveLogs(?object $actor): bool
    {
        if (! $actor) {
            return false;
        }

        if (self::isSuperAdmin($actor)) {
            return true;
        }

        return $actor instanceof \App\Models\User
            && (bool) ($actor->can_view_security_logs ?? false);
    }
}
