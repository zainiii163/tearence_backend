<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Stevebauman\Location\Facades\Location;

/**
 * Derives privacy-safe request attributes. Raw IP addresses and user agents
 * never leave this class.
 */
class RequestFingerprint
{
    public static function device(?string $userAgent): ?string
    {
        if (! $userAgent) {
            return null;
        }

        $ua = strtolower($userAgent);

        if (preg_match('/ipad|tablet|kindle|silk|android(?!.*mobile)/', $ua)) {
            return 'tablet';
        }
        if (preg_match('/mobile|iphone|ipod|android|blackberry|opera mini|iemobile/', $ua)) {
            return 'mobile';
        }

        return 'desktop';
    }

    public static function browser(?string $userAgent): ?string
    {
        if (! $userAgent) {
            return null;
        }

        $ua = strtolower($userAgent);

        return match (true) {
            str_contains($ua, 'edg/'), str_contains($ua, 'edge/') => 'Edge',
            str_contains($ua, 'opr/'), str_contains($ua, 'opera') => 'Opera',
            str_contains($ua, 'samsungbrowser') => 'Samsung Internet',
            str_contains($ua, 'firefox'), str_contains($ua, 'fxios') => 'Firefox',
            str_contains($ua, 'chrome'), str_contains($ua, 'crios') => 'Chrome',
            str_contains($ua, 'safari') => 'Safari',
            default => 'Other',
        };
    }

    /**
     * Approximate city/country only. Local and private addresses are skipped;
     * lookups are cached under a hashed key.
     */
    public static function location(?string $ip): array
    {
        $empty = ['country' => null, 'city' => null];

        if (! $ip || in_array($ip, ['127.0.0.1', '::1'], true)) {
            return $empty;
        }

        $key = 'request-geo:'.hash('sha256', $ip);

        return Cache::remember($key, (int) config('platform_activity.geo_cache_seconds', 3600), function () use ($ip) {
            try {
                $position = Location::get($ip);

                return [
                    'country' => $position?->countryName ?: null,
                    'city' => $position?->cityName ?: null,
                ];
            } catch (\Throwable $e) {
                return ['country' => null, 'city' => null];
            }
        });
    }

    public static function ipHash(?string $ip): ?string
    {
        if (! $ip) {
            return null;
        }

        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
