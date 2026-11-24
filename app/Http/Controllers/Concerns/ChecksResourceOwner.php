<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\Auth;

/** Server-side owner-or-admin check for edit and delete routes. */
trait ChecksResourceOwner
{
    protected function isAdminCaller(): bool
    {
        $user = Auth::guard('api')->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    /** True when the logged-in customer owns the record (owner id may be null) or is an admin. */
    protected function ownsOrIsAdmin($ownerId): bool
    {
        $authId = Auth::guard('api')->id();
        if ($authId === null) {
            return false;
        }

        return ($ownerId !== null && (int) $ownerId === (int) $authId) || $this->isAdminCaller();
    }
}
