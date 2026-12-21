<?php

namespace App\Services\Platform;

use App\Http\Middleware\AssignCorrelationId;
use App\Models\Customer;
use App\Models\LoginLog;
use App\Models\PlatformActivityEvent;
use App\Models\User;
use App\Support\RequestFingerprint;
use App\Support\SensitiveDataFilter;
use App\Support\ActivityPrivacy;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Best-effort activity writer. It never throws into the request that it is
 * recording, so an analytics failure can never break login or posting.
 */
class PlatformActivityLogger
{
    /** The ledger table is created by migrations before any request. */
    private static ?bool $tableReady = null;

    public function record(string $eventType, array $data = []): ?PlatformActivityEvent
    {
        try {
            if (! (self::$tableReady ??= Schema::hasTable('platform_activity_events'))) {
                return null;
            }

            $request = request();
            // jwt.any/AdminMiddleware have already resolved the actor onto the
            // default guard; callers may pass it explicitly. Do not probe guards
            // again here (that cost repeats for every event).
            $actor = $data['actor'] ?? ($request ? $request->user() : null);
            $ip = $request?->ip();
            $geo = RequestFingerprint::location($ip);
            $userAgent = $request?->userAgent();

            $email = $data['actor_email'] ?? ($actor->email ?? null);
            $metadata = ActivityPrivacy::metadata($data['metadata'] ?? []);
            [$errorCode, $errorSummary] = ActivityPrivacy::error(isset($data['http_status']) ? (int) $data['http_status'] : null);
            $encoded = json_encode($metadata);
            $max = (int) config('platform_activity.max_metadata_bytes', 4000);
            if (is_string($encoded) && strlen($encoded) > $max) {
                $metadata = ['truncated' => true];
            }

            return PlatformActivityEvent::create([
                'event_id' => (string) Str::uuid(),
                'login_log_id' => $data['login_log_id'] ?? null,
                'event_type' => mb_substr($eventType, 0, 64),
                'category' => $data['category'] ?? $this->categoryFor($eventType),
                'actor_type' => $data['actor_type'] ?? $this->actorType($actor),
                'actor_id' => $data['actor_id'] ?? $this->actorId($actor),
                'actor_email' => $email ? mb_substr(strtolower(trim((string) $email)), 0, 191) : null,
                'platform' => $request?->attributes->get('analytics_platform', 'website') ?? 'website',
                'source' => isset($data['source']) ? mb_substr((string) $data['source'], 0, 40) : null,
                'ip_hash' => RequestFingerprint::ipHash($ip),
                'country' => $data['country'] ?? $geo['country'],
                'city' => $data['city'] ?? $geo['city'],
                'device_type' => $data['device_type'] ?? RequestFingerprint::device($userAgent),
                'browser' => $data['browser'] ?? RequestFingerprint::browser($userAgent),
                'http_method' => $data['http_method'] ?? $request?->method(),
                'http_status' => $data['http_status'] ?? null,
                'correlation_id' => $data['correlation_id'] ?? $request?->attributes->get(AssignCorrelationId::ATTRIBUTE),
                'error_code' => $errorCode,
                'error_summary' => $errorSummary,
                'metadata' => $metadata,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::debug('Platform activity log failed');

            return null;
        }
    }

    /** Mirrors a login_logs row without copying raw IP, user agent or coordinates. */
    public function recordLogin(LoginLog $log): ?PlatformActivityEvent
    {
        $successful = (bool) $log->successful;
        $event = $successful ? 'login' : 'login_failed';

        if (str_starts_with((string) $log->event, '2fa')) {
            $event = 'two_factor_'.($successful ? 'success' : 'failed');
        }

        return $this->record($event, [
            'login_log_id' => $log->id,
            'actor_type' => in_array($log->actor_type, ['user', 'customer'], true) ? $log->actor_type : 'guest',
            'actor_id' => $log->actor_id,
            'actor_email' => $log->email,
            'source' => $log->is_admin_backend ? 'admin' : 'web',
            'country' => $log->country,
            'city' => $log->city,
            'http_status' => $successful ? 200 : 401,
            'error_code' => $log->failure_reason,
            'error_summary' => $successful ? null : 'Login failed',
            'metadata' => ['guard' => $log->guard, 'login_log_id' => (int) $log->id],
        ]);
    }

    private function categoryFor(string $eventType): string
    {
        return match (true) {
            str_starts_with($eventType, 'admin_') => 'admin',
            str_starts_with($eventType, 'posting_') => 'content',
            str_contains($eventType, 'payment'), str_contains($eventType, 'purchase') => 'payments',
            in_array($eventType, [
                'login', 'login_failed', 'signup', 'signup_failed',
                'verification_success', 'verification_failed',
                'password_reset_attempt', 'two_factor_attempt',
                'two_factor_success', 'two_factor_failed', 'account_action',
            ], true) => 'accounts',
            default => 'other',
        };
    }

    private function actorType(?object $actor): string
    {
        if ($actor instanceof User) {
            return 'user';
        }
        if ($actor instanceof Customer) {
            return 'customer';
        }

        return 'guest';
    }

    private function actorId(?object $actor): ?int
    {
        if (! $actor) {
            return null;
        }

        $id = $actor->customer_id ?? $actor->user_id ?? $actor->id ?? null;

        return $id !== null ? (int) $id : null;
    }
}
