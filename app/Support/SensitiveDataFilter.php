<?php

namespace App\Support;

/**
 * Removes secrets and unnecessary personal data before anything is written to
 * the activity ledger. Key-based redaction plus token/email patterns.
 */
class SensitiveDataFilter
{
    public const REDACTED = '[redacted]';

    private const SENSITIVE_KEY = '/pass(word)?|pwd|token|otp|secret|api[_-]?key|authorization|cookie|card|cvv|cvc|iban|account[_-]?number|private[_-]?key|session|credential|bearer|refresh/i';

    public static function scrub($value, int $depth = 0)
    {
        if ($depth > 4) {
            return '[truncated]';
        }

        if (is_array($value)) {
            $out = [];
            $count = 0;

            foreach ($value as $key => $item) {
                if (++$count > 50) {
                    $out['__truncated'] = true;
                    break;
                }

                $out[$key] = self::isSensitiveKey((string) $key)
                    ? self::REDACTED
                    : self::scrub($item, $depth + 1);
            }

            return $out;
        }

        if (is_string($value)) {
            $value = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer '.self::REDACTED, $value) ?? $value;
            $value = preg_replace('/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/', '[email]', $value) ?? $value;

            return mb_substr($value, 0, 500);
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return '[unserialisable]';
    }

    public static function isSensitiveKey(string $key): bool
    {
        return (bool) preg_match(self::SENSITIVE_KEY, $key);
    }
}
