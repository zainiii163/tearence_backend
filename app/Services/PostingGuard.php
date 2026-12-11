<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One place for the anti-scam checks used by the posting middleware:
 * restricted members, post limits (weekly for members without a subscription, monthly by plan for subscribers), and a text screen.
 */
class PostingGuard
{
    public const WEEKLY_LIMIT_UNVERIFIED = 1;
    public const WEEKLY_LIMIT_UNSUBSCRIBED = 2;

    /** Text fields that describe an advert. Contact links/numbers are checked here for unverified members. */
    private const DESCRIPTIVE_FIELDS = ['title', 'name', 'description', 'overview', 'content', 'tagline', 'summary', 'details', 'body'];

    /** Free-text fields scanned for scam phrases (includes chat and comments). */
    private const TEXT_FIELDS = ['title', 'name', 'description', 'overview', 'content', 'tagline', 'summary', 'details', 'body', 'message', 'comment', 'text', 'subject'];

    private const SCAM_PATTERNS = [
        '/\bwestern\s*union\b/i',
        '/\bmoney\s*gram\b/i',
        '/\badvance\s+fee\b/i',
        '/\bpay(ment)?\b.{0,25}\bgift\s*cards?\b/i',
        '/\bgift\s*cards?\b.{0,25}\bpay(ment)?\b/i',
        '/\bdouble\s+your\s+(money|bitcoin|crypto|investment)\b/i',
        '/\bguaranteed\s+(profit|returns?|income)\b/i',
        '/\brecover(y)?\b.{0,20}\b(lost|stolen)\b.{0,20}\b(funds?|bitcoin|crypto|money)\b/i',
        '/\bsend\s+(the\s+)?(money|deposit|payment)\s+first\b/i',
        '/\bcash\s*app\s+only\b/i',
    ];

    public static function isRestricted($user): bool
    {
        return (bool) ($user->is_restricted ?? false);
    }

    /** WWA admins and listed staff accounts (POSTING_EXEMPT_EMAILS) skip every posting limit and check. */
    public static function isStaff($user): bool
    {
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }
        $email = strtolower((string) ($user->email ?? ''));

        return $email !== '' && in_array($email, array_map('strtolower', (array) config('app.posting_exempt_emails', [])), true);
    }

    public static function isTrusted($user): bool
    {
        if (self::isStaff($user)) {
            return true;
        }

        return in_array($user->kyc_status ?? 'not_verified', ['verified', 'disabled'], true);
    }

    public static function restrictedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Your account has been restricted. Please contact support.',
            'code' => 'ACCOUNT_RESTRICTED',
        ], 403);
    }

    /**
     * Posting allowance: subscribers get their plan's monthly limit (Basic 4, Standard 6, Premium 8);
     * members without a subscription get 2 a week, or 1 a week until their ID is verified.
     */
    public static function checkPostingLimit(Request $request, $user): ?JsonResponse
    {
        if (! self::countsTowardsLimit($request, $user)) {
            return null;
        }

        // Only checks the allowance. The post is counted after it has been saved
        // (recordPost, called from EnsureVerifiedToPost), so a rejected or invalid
        // attempt never uses up the member's weekly or monthly allowance.
        return self::limitReachedResponse($user);
    }

    /** True when this request is a new post that uses the member's allowance. */
    public static function countsTowardsLimit(Request $request, $user): bool
    {
        if (self::isStaff($user) || ! $request->isMethod('POST') || preg_match('~upload|comments~', $request->path())) {
            return false;
        }

        // Free business-page posts have their own limit (6 vacancies, 6 adverts per business page,
        // enforced in the controllers), so they do not use the weekly or monthly allowance.
        return ! self::isBusinessPagePost($request);
    }

    /** A vacancy or advert that goes only on the member's own business page. */
    public static function isBusinessPagePost(Request $request): bool
    {
        if (! $request->isMethod('POST') || ! preg_match('~^api/v1/(jobs|promoted-adverts)/?$~', $request->path())) {
            return false;
        }

        return $request->input('placement') === 'business_page' || $request->boolean('page_only');
    }

    /** Counts one post against the member's allowance; returns an error response when it is used up. */
    public static function consumeQuota($user): ?JsonResponse
    {
        if ($blocked = self::limitReachedResponse($user)) {
            return $blocked;
        }
        self::recordPost($user);

        return null;
    }

    /** Error response when the member has no posts left in this period, otherwise null. */
    public static function limitReachedResponse($user): ?JsonResponse
    {
        $quota = self::quotaFor($user);
        if (! $quota) {
            return null;
        }

        if ((int) Cache::get($quota['key'], 0) >= $quota['limit']) {
            return response()->json(['success' => false, 'message' => $quota['message'], 'code' => $quota['code']], 429);
        }

        return null;
    }

    /** Adds one saved post to the member's count for this period. */
    public static function recordPost($user): void
    {
        $quota = self::quotaFor($user);
        if (! $quota) {
            return;
        }

        Cache::add($quota['key'], 0, $quota['expires']);
        Cache::increment($quota['key']);
    }

    /**
     * The member's allowance for the current period, or null for staff (no limit).
     *
     * @return array{limit:int,key:string,expires:\Illuminate\Support\Carbon,message:string,code:string}|null
     */
    private static function quotaFor($user): ?array
    {
        if (self::isStaff($user)) {
            return null;
        }

        $plan = null;
        try {
            $plan = app(SubscriptionMembershipService::class)->activeFor((int) $user->customer_id)?->plan;
        } catch (\Throwable $e) {
            report($e);
        }

        if ($plan && $plan->monthly_posts !== null) {
            $limit = (int) $plan->monthly_posts;

            return [
                'limit' => $limit,
                'key' => 'post_count_month:'.$user->customer_id.':'.now()->format('Ym'),
                'expires' => now()->endOfMonth(),
                'message' => "You have used all {$limit} adverts for this month on your {$plan->name} plan. Upgrade your plan at worldwideadverts.info/dashboard?tab=subscriptions to post more.",
                'code' => 'POST_LIMIT_REACHED',
            ];
        }

        $verified = self::isTrusted($user);
        $limit = $verified ? self::WEEKLY_LIMIT_UNSUBSCRIBED : self::WEEKLY_LIMIT_UNVERIFIED;

        return [
            'limit' => $limit,
            'key' => 'post_count_week:'.$user->customer_id.':'.now()->format('oW'),
            'expires' => now()->endOfWeek(),
            'message' => $verified
                ? "You have reached your limit of {$limit} adverts a week. Subscribe at worldwideadverts.info/dashboard?tab=subscriptions to post up to 8 a month and more."
                : 'Unverified members can post once a week. Verify your ID at worldwideadverts.info/kyc-verification to post more, or subscribe for a higher allowance.',
            'code' => $verified ? 'POST_LIMIT_REACHED' : 'VERIFICATION_REQUIRED',
        ];
    }

    /** Posts left in the current period, or null when the member has no limit. */
    public static function postsRemaining($user): ?int
    {
        $quota = self::quotaFor($user);
        if (! $quota) {
            return null;
        }

        return max(0, $quota['limit'] - (int) Cache::get($quota['key'], 0));
    }

    /** Returns an error response when the submitted text looks like a scam (or breaks the new-member rules). */
    public static function screen(Request $request, $user): ?JsonResponse
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return null;
        }
        if (self::isStaff($user)) {
            return null;
        }

        $trusted = self::isTrusted($user);

        foreach (self::TEXT_FIELDS as $field) {
            $value = $request->input($field);
            if (! is_string($value) || $value === '') {
                continue;
            }

            foreach (self::SCAM_PATTERNS as $pattern) {
                if (preg_match($pattern, $value)) {
                    return self::blocked($request, $user, $field, 'This looks like a scam phrase (for example advance fees, gift card payments or guaranteed returns). Please rewrite it.');
                }
            }

            if (! $trusted && in_array($field, self::DESCRIPTIVE_FIELDS, true)
                && (preg_match('~(https?://|www\.)\S+~i', $value)
                    || preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $value)
                    || preg_match('/(?:\d[\s().-]*){8,}/', $value))) {
                return self::blocked($request, $user, $field, 'Links, emails and phone numbers are not allowed in the title or description until you verify your ID (worldwideadverts.info/kyc-verification). Use the contact fields instead.', 'VERIFICATION_REQUIRED');
            }
        }

        return null;
    }

    private static function blocked(Request $request, $user, string $field, string $message, string $code = 'CONTENT_BLOCKED'): JsonResponse
    {
        Log::warning('Posting blocked', [
            'customer_id' => $user->customer_id ?? null,
            'ip' => $request->ip(),
            'path' => $request->path(),
            'field' => $field,
            'code' => $code,
        ]);

        return response()->json(['success' => false, 'message' => $message, 'code' => $code], 422);
    }
}
