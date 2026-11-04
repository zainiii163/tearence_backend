<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One place for the anti-scam checks used by the posting middleware:
 * restricted members, a weekly limit for members without verified ID, and a text screen.
 */
class PostingGuard
{
    public const WEEKLY_LIMIT_UNVERIFIED = 1;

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

    public static function isTrusted($user): bool
    {
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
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

    /** Returns an error response when a member without verified ID has used up this week's post. */
    public static function checkWeeklyLimit(Request $request, $user): ?JsonResponse
    {
        if (self::isTrusted($user) || ! $request->isMethod('POST') || preg_match('~upload|comments~', $request->path())) {
            return null;
        }

        $key = 'post_count_week:'.$user->customer_id.':'.now()->format('oW');
        Cache::add($key, 0, now()->endOfWeek());
        $count = Cache::increment($key);

        if ($count > self::WEEKLY_LIMIT_UNVERIFIED) {
            return response()->json([
                'success' => false,
                'message' => 'Unverified members can post once a week. Verify your ID at worldwideadverts.info/kyc-verification to post more.',
                'code' => 'VERIFICATION_REQUIRED',
            ], 429);
        }

        return null;
    }

    /** Returns an error response when the submitted text looks like a scam (or breaks the new-member rules). */
    public static function screen(Request $request, $user): ?JsonResponse
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return null;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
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
