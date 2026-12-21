<?php

namespace App\Http\Middleware;

use App\Services\Platform\PlatformActivityLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records mutations (signup, verification, posting, account actions) without
 * storing request bodies. Login events are recorded by LoginAuditService and
 * admin access by AdminAccessService, so those paths are excluded here.
 */
class RecordPlatformActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->record($request, $response);
        } catch (\Throwable $e) {
            Log::debug('Platform activity middleware failed');
        }

        return $response;
    }

    private function record(Request $request, Response $response): void
    {
        if (! config('platform_activity.record_mutations', true)) {
            return;
        }

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            if ($request->isMethod('GET')) {
                $this->recordSearch($request, $response);
            }

            return;
        }

        $path = $this->path($request);

        foreach ((array) config('platform_activity.excluded_prefixes', []) as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return;
            }
        }

        $status = $response->getStatusCode();
        $event = 'account_action';

        if (str_starts_with($path, 'auth/register')) {
            $event = $status < 400 ? 'signup' : 'signup_failed';
        } elseif (str_starts_with($path, 'auth/verify') || str_starts_with($path, 'verification')) {
            $event = $status < 400 ? 'verification_success' : 'verification_failed';
        } elseif (str_starts_with($path, 'auth/forgot') || str_starts_with($path, 'auth/reset')) {
            $event = 'password_reset_attempt';
        } elseif (str_starts_with($path, 'auth/2fa')) {
            $event = 'two_factor_attempt';
        } else {
            foreach ((array) config('platform_activity.posting_prefixes', []) as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    $event = 'posting_activity';
                    break;
                }
            }
        }

        $email = str_starts_with($path, 'auth/') ? $request->input('email') : null;

        app(PlatformActivityLogger::class)->record($event, [
            'actor_email' => is_string($email) ? $email : null,
            'source' => 'web',
            'http_method' => $request->method(),
            'http_status' => $status,
            'error_code' => $status >= 400 ? 'http_'.$status : null,
        ]);
    }

    /**
     * Records a successful search operation without the search text.
     */
    private function recordSearch(Request $request, Response $response): void
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            return;
        }

        $path = $this->path($request);
        if ((int) $request->input('page', 1) !== 1
            || (int) $request->input('pagination.page', 1) !== 1
            || (int) $request->input('offset', 0) !== 0) {
            return;
        }

        foreach ((array) config('platform_activity.search_excluded_prefixes', []) as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return;
            }
        }
        foreach ((array) config('platform_activity.search_excluded_fragments', []) as $fragment) {
            if ($fragment !== '' && str_contains($path, $fragment)) {
                return;
            }
        }

        // A term on any public result endpoint is a submitted search; the
        // explicit map documents endpoints whose key is unusual.
        $termKeys = config('platform_activity.submitted_search_paths', [])[$path]
            ?? config('platform_activity.search_query_keys', []);
        $term = null;
        foreach ((array) $termKeys as $key) {
            $value = $request->query($key);
            if (is_string($value) && trim($value) !== '') {
                $term = trim($value);
                break;
            }
        }

        if ($term === null) {
            return;
        }

        $decoded = json_decode((string) $response->getContent(), true);

        app(PlatformActivityLogger::class)->record('search', [
            'category' => 'content',
            'source' => 'web',
            'http_method' => 'GET',
            'http_status' => $status,
            'metadata' => [
                'search_kind' => 'submitted',
                'query_hash' => hash('sha256', mb_strtolower($term)),
                'query_length' => mb_strlen($term),
                'result_count' => $this->resultCount($decoded),
            ],
        ]);
    }

    private function path(Request $request): string
    {
        return preg_replace('#^api/v\d+/#', '', ltrim($request->path(), '/')) ?? $request->path();
    }

    private function resultCount($decoded): ?int
    {
        if (! is_array($decoded)) {
            return null;
        }

        $data = $decoded['data'] ?? $decoded;

        if (is_array($data)) {
            if (isset($data['total']) && is_numeric($data['total'])) {
                return (int) $data['total'];
            }
            if (isset($data['items']) && is_array($data['items'])) {
                return count($data['items']);
            }
            if (array_is_list($data)) {
                return count($data);
            }
        }

        if (isset($decoded['meta']['total']) && is_numeric($decoded['meta']['total'])) {
            return (int) $decoded['meta']['total'];
        }

        return null;
    }
}
