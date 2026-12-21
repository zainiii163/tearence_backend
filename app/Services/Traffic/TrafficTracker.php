<?php

namespace App\Services\Traffic;

use App\Models\TrafficEvent;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Validates and stores one public pageview.
 *
 * No raw IP address, user agent or referrer URL is persisted. The visitor
 * identifier is a daily-rotating HMAC used only for estimated unique counts.
 */
class TrafficTracker
{
    public function track(array $data, Request $request): ?TrafficEvent
    {
        $path = $this->normalizePath((string) ($data['path'] ?? ''));
        if ($path === null || $this->isExcluded($path)) {
            return null;
        }

        $userAgent = trim((string) $request->userAgent());
        if ($this->isBot($userAgent)) {
            return null;
        }

        $eventId = (string) ($data['event_id'] ?? '');
        if ($eventId === '') {
            return null;
        }

        $sessionId = (string) ($data['session_id'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $sessionId)) {
            $sessionId = Str::random(32);
        }

        // Daily rotation limits long-term linkability while still supporting
        // "estimated unique visitors" for a range.
        $visitorHash = hash_hmac(
            'sha256',
            implode('|', [$request->ip() ?? '', $userAgent, Carbon::now()->toDateString()]),
            (string) config('app.key')
        );

        $attributes = [
            'platform' => $data['platform'] ?? $request->attributes->get('analytics_platform', 'website'),
            'session_id' => $sessionId,
            'visitor_hash' => $visitorHash,
            'path' => $path,
            'category' => $this->categoryForPath($path),
            'referrer_host' => $this->referrerHost($data['referrer'] ?? null, $request),
            'device_type' => $this->deviceType($userAgent),
            'browser' => $this->browser($userAgent),
            'created_at' => Carbon::now(),
        ];

        try {
            // event_id is unique: retries and double-fired route changes are ignored.
            return TrafficEvent::firstOrCreate(['event_id' => $eventId], $attributes);
        } catch (QueryException $e) {
            // Lost a race against the same event id.
            return TrafficEvent::where('event_id', $eventId)->first();
        }
    }

    public function categoryForPath(string $path): string
    {
        $best = 'other';
        $bestLength = -1;

        foreach ((array) config('traffic.categories', []) as $prefix => $category) {
            if ($prefix === '/') {
                if ($path === '/' && $bestLength < 0) {
                    $best = 'home';
                    $bestLength = 0;
                }
                continue;
            }

            if ($path === $prefix || str_starts_with($path, rtrim($prefix, '/').'/')) {
                if (strlen($prefix) > $bestLength) {
                    $best = $category;
                    $bestLength = strlen($prefix);
                }
            }
        }

        return $best;
    }

    private function normalizePath(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $path = parse_url($raw, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            $path = '/';
        }

        $path = preg_replace('#/+#', '/', $path) ?? $path;
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        $path = preg_replace('/[\x00-\x1F\x7F]/u', '', $path) ?? $path;
        // Never store email addresses that may appear in a URL segment.
        $path = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $path) ?? $path;

        if (! str_starts_with($path, '/')) {
            return null;
        }

        return mb_substr($path, 0, 512);
    }

    private function isExcluded(string $path): bool
    {
        foreach ((array) config('traffic.excluded_prefixes', []) as $prefix) {
            $prefix = rtrim((string) $prefix, '/');
            if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix.'/'))) {
                return true;
            }
        }

        return false;
    }

    private function isBot(string $userAgent): bool
    {
        if ($userAgent === '') {
            return true;
        }

        $ua = strtolower($userAgent);
        foreach ((array) config('traffic.bot_patterns', []) as $pattern) {
            $pattern = strtolower((string) $pattern);
            if ($pattern !== '' && str_contains($ua, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function referrerHost(?string $referrer, Request $request): ?string
    {
        if (! $referrer) {
            return null;
        }

        $host = parse_url($referrer, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower(preg_replace('/^www\./', '', $host) ?? $host);
        if ($host === strtolower($request->getHost())) {
            return null; // internal navigation is not a referrer
        }

        return mb_substr($host, 0, 255);
    }

    private function deviceType(string $userAgent): string
    {
        $ua = strtolower($userAgent);

        if (preg_match('/ipad|tablet|kindle|silk|android(?!.*mobile)/', $ua)) {
            return 'tablet';
        }

        if (preg_match('/mobile|iphone|ipod|android|blackberry|opera mini|iemobile/', $ua)) {
            return 'mobile';
        }

        return 'desktop';
    }

    private function browser(string $userAgent): string
    {
        $ua = strtolower($userAgent);

        if (str_contains($ua, 'edg/') || str_contains($ua, 'edge/')) {
            return 'Edge';
        }
        if (str_contains($ua, 'opr/') || str_contains($ua, 'opera')) {
            return 'Opera';
        }
        if (str_contains($ua, 'samsungbrowser')) {
            return 'Samsung Internet';
        }
        if (str_contains($ua, 'firefox') || str_contains($ua, 'fxios')) {
            return 'Firefox';
        }
        if (str_contains($ua, 'chrome') || str_contains($ua, 'crios')) {
            return 'Chrome';
        }
        if (str_contains($ua, 'safari')) {
            return 'Safari';
        }

        return 'Other';
    }
}
