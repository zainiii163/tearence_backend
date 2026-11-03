<?php

namespace App\Http\Middleware;

use App\Helpers\CommunityAuthHelper;
use App\Services\PostingGuard;
use Closure;
use Illuminate\Http\Request;

/** Anti-scam checks for routes that do not need a verified email (chat, reviews, pledges): restricted members and text screening. */
class EnsureTrustedPoster
{
    public function handle(Request $request, Closure $next)
    {
        $user = CommunityAuthHelper::authUser();
        if (! $user) {
            return $next($request);
        }
        if (PostingGuard::isRestricted($user)) {
            return PostingGuard::restrictedResponse();
        }
        if ($blocked = PostingGuard::screen($request, $user)) {
            return $blocked;
        }

        return $next($request);
    }
}
