<?php

namespace App\Services\Platform;

use App\Models\Customer;
use App\Support\ActivityPrivacy;
use Illuminate\Support\Facades\DB;

class CustomerTimelineService
{
    public function get(Customer $customer, array $filters, $from, $to): array
    {
        $activity = DB::table('platform_activity_events as a')
            ->where('a.actor_type', 'customer')->where('a.actor_id', $customer->customer_id)
            ->selectRaw("CONCAT('activity:', a.id) as id, a.id as sort_id,
                CASE WHEN a.login_log_id IS NULL THEN 'activity' ELSE 'login' END as source,
                a.event_type, a.platform, a.source as origin, a.country, a.city,
                a.device_type, a.browser, a.http_status, a.correlation_id, a.created_at");

        $logins = DB::table('login_logs as l')
            ->where('l.is_admin_backend', false)
            ->where(function ($query) use ($customer) {
                $query->where(function ($q) use ($customer) {
                    $q->where('l.actor_type', 'customer')->where('l.actor_id', $customer->customer_id);
                })->orWhere(function ($q) use ($customer) {
                    $q->whereNull('l.actor_id')->where('l.email', $customer->email)
                        ->whereIn('l.actor_type', ['customer', 'guest', 'unknown']);
                });
            })
            ->whereNotExists(function ($query) use ($customer) {
                $query->selectRaw('1')->from('platform_activity_events as mirror')
                    ->where('mirror.actor_type', 'customer')
                    ->where('mirror.actor_id', $customer->customer_id)
                    ->where(function ($q) {
                        $q->whereColumn('mirror.login_log_id', 'l.id')
                            ->orWhere(function ($legacy) {
                                // Pre-link mirrors: require exact identity, time and event.
                                $legacy->whereNull('mirror.login_log_id')
                                    ->whereColumn('mirror.created_at', 'l.created_at')
                                    ->whereRaw("mirror.event_type = CASE
                                        WHEN l.event LIKE '2fa%' THEN IF(l.successful, 'two_factor_success', 'two_factor_failed')
                                        ELSE IF(l.successful, 'login', 'login_failed') END")
                                    ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(mirror.metadata, '$.guard')) = l.guard");
                            });
                    });
            })
            ->selectRaw("CONCAT('login:', l.id) as id, l.id as sort_id, 'login' as source,
                CASE WHEN l.event LIKE '2fa%' THEN IF(l.successful, 'two_factor_success', 'two_factor_failed')
                ELSE IF(l.successful, 'login', 'login_failed') END as event_type,
                'website' as platform, 'web' as origin, l.country, l.city,
                NULL as device_type, NULL as browser, IF(l.successful, 200, 401) as http_status,
                NULL as correlation_id, l.created_at");

        foreach (['a' => $activity, 'l' => $logins] as $alias => $query) {
            $query->when($from, fn ($q) => $q->where($alias.'.created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where($alias.'.created_at', '<=', $to));
        }

        $query = DB::query()->fromSub($activity->unionAll($logins), 'timeline')
            ->when($filters['event_type'] ?? null, fn ($q, $type) => $q->where('event_type', $type));
        $failed = (clone $query)->where('http_status', '>=', 400)->count();
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50), ['*'], 'page', (int) ($filters['page'] ?? 1));
        $items = collect($paginator->items())->map(function ($row) {
            $item = (array) $row;
            unset($item['sort_id']);
            $item['http_status'] = $item['http_status'] === null ? null : (int) $item['http_status'];
            [$item['error_code'], $item['error_summary']] = ActivityPrivacy::error($item['http_status']);
            $item['created_at'] = \Illuminate\Support\Carbon::parse($item['created_at'])->toIso8601String();

            return $item;
        })->all();

        return [
            'items' => $items,
            'failed_operations_count' => $failed,
            'pagination' => ['page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
        ];
    }
}
