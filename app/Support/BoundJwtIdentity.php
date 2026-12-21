<?php

namespace App\Support;

use Illuminate\Http\Request;
use Throwable;

/** Verify with the installed JWT library, then select exactly one provider. */
class BoundJwtIdentity
{
    public static function resolve(Request $request): ?object
    {
        if (! $request->bearerToken()) {
            return null;
        }

        try {
            $payload = app('tymon.jwt')->setToken($request->bearerToken())->getPayload();
            $binding = $payload->get('prv');
            if (! is_string($binding) || $binding === '') {
                return null;
            }
            foreach (['admin', 'api'] as $guardName) {
                $provider = config("auth.guards.{$guardName}.provider");
                $model = config("auth.providers.{$provider}.model");
                if (! is_string($model) || ! hash_equals(sha1($model), $binding)) {
                    continue;
                }
                $guard = auth($guardName);
                $guard->forgetUser();
                $guard->setRequest($request);
                $actor = $guard->setToken($request->bearerToken())->user();
                if (! $actor instanceof $model) {
                    return null;
                }
                $request->attributes->set('resolved_admin_identity', $actor);

                return $actor;
            }
        } catch (Throwable $exception) {
            // Authentication failure must never log the token or exception text.
        }

        return null;
    }
}
