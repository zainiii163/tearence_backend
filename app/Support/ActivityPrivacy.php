<?php

namespace App\Support;

/** Stored error text is generated from status codes, never response/user text. */
class ActivityPrivacy
{
    public static function error(?int $status): array
    {
        if ($status === null || $status < 400) {
            return [null, null];
        }

        $summary = match ($status) {
            400 => 'Invalid request',
            401 => 'Authentication required',
            403 => 'Access denied',
            404 => 'Resource not found',
            409 => 'Request conflict',
            422 => 'Validation failed',
            429 => 'Too many requests',
            default => $status >= 500 ? 'Service error' : 'Request failed',
        };

        return ['http_'.$status, $summary];
    }

    public static function metadata(array $input): array
    {
        $out = [];
        if (isset($input['query_hash']) && is_string($input['query_hash'])
            && preg_match('/^[a-f0-9]{64}$/', $input['query_hash'])) {
            $out['query_hash'] = $input['query_hash'];
        }
        foreach (['query_length', 'result_count', 'target_customer_id', 'login_log_id'] as $key) {
            if (isset($input[$key]) && is_int($input[$key]) && $input[$key] >= 0) {
                $out[$key] = $input[$key];
            }
        }
        foreach ([
            'guard' => ['api', 'admin'],
            'capability' => ['super', 'analytics', 'sensitive'],
            'search_kind' => ['submitted'],
            'endpoint' => ['platform-analytics.summary', 'platform-analytics.activity',
                'customer-troubleshooting.search', 'customer-troubleshooting.timeline'],
        ] as $key => $allowed) {
            if (isset($input[$key]) && in_array($input[$key], $allowed, true)) {
                $out[$key] = $input[$key];
            }
        }

        return $out;
    }
}
