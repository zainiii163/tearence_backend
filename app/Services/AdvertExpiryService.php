<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Plan-based advert expiry: free 1 week, subscribers 30 days or until sold, jobs 30 days. */
class AdvertExpiryService
{
    public static function rule(string $type): ?array
    {
        $rule = config("advert_expiry.tables.{$type}");

        return $rule ? $rule + ['group_rule' => config("advert_expiry.groups.{$rule['group']}")] : null;
    }

    /** SQL that is true when the advert's owner has a running subscription. */
    private function subscribedSql(array $rule): string
    {
        $table = $rule['table'];
        $owner = "`{$table}`.`{$rule['owner_column']}`";
        $running = "s.status IN ('active','cancelled') AND s.expires_at > NOW()";

        if ($rule['owner'] === 'users') {
            return "EXISTS (SELECT 1 FROM users u JOIN customer c ON c.email = u.email JOIN user_subscriptions s ON s.user_id = c.customer_id WHERE u.user_id = {$owner} AND {$running})";
        }

        return "EXISTS (SELECT 1 FROM user_subscriptions s WHERE s.user_id = {$owner} AND {$running})";
    }

    /** SQL that is true when the advert's owner is NOT a platform account that never expires (Worldwide Adverts' own content). */
    private function notExemptSql(array $rule, array $emails): string
    {
        $owner = "`{$rule['table']}`.`{$rule['owner_column']}`";
        $in = implode(',', array_fill(0, count($emails), '?'));
        [$table, $key] = $rule['owner'] === 'users' ? ['users', 'user_id'] : ['customer', 'customer_id'];

        return "NOT EXISTS (SELECT 1 FROM {$table} x WHERE x.{$key} = {$owner} AND x.email IN ({$in}))";
    }

    /** Switch off adverts past their limit. Returns counts per type. */
    public function run(): array
    {
        $startsOn = CarbonImmutable::parse(config('advert_expiry.starts_on'))->startOfDay();
        $now = CarbonImmutable::now();
        $counts = [];

        foreach (config('advert_expiry.tables') as $type => $rule) {
            $table = $rule['table'];
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'expired_at') || ! Schema::hasTable('user_subscriptions')) {
                continue;
            }
            try {
                $counts[$type] = $this->expireTable($rule, $now, $startsOn);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $counts;
    }

    private function expireTable(array $rule, CarbonImmutable $now, CarbonImmutable $startsOn): int
    {
        $table = $rule['table'];
        $group = config("advert_expiry.groups.{$rule['group']}");
        $subscribed = $this->subscribedSql($rule);
        $clock = "GREATEST(COALESCE(`{$table}`.`renewed_at`, `{$table}`.`created_at`, ?), ?)";
        $start = $startsOn->toDateTimeString();
        $total = 0;

        $emails = array_values(array_filter((array) config('advert_expiry.exempt_emails', [])));
        $live = function () use ($table, $rule, $emails) {
            $q = DB::table($table)->where($rule['on']);

            return $emails ? $q->whereRaw($this->notExemptSql($rule, $emails), $emails) : $q;
        };

        // Properties and vehicles marked sold or let come down for everyone
        if (! empty($rule['sold_column']) && Schema::hasColumn($table, $rule['sold_column'])) {
            $total += $live()->whereIn($rule['sold_column'], ['sold', 'let'])->update($rule['off']);
        }

        if ($group['free_days'] !== null) {
            $total += $live()->whereRaw("NOT ({$subscribed})")
                ->whereRaw("{$clock} < ?", [$start, $start, $now->subDays($group['free_days'])->toDateTimeString()])
                ->update($rule['off'] + ['expired_at' => $now]);
        }
        if ($group['subscriber_days'] !== null) {
            $total += $live()->whereRaw($subscribed)
                ->whereRaw("{$clock} < ?", [$start, $start, $now->subDays($group['subscriber_days'])->toDateTimeString()])
                ->update($rule['off'] + ['expired_at' => $now]);
        }

        return $total;
    }

    /** Days a renewed advert of this type runs for this owner (null = until sold). */
    public function daysFor(array $rule, bool $subscribed): ?int
    {
        $group = config("advert_expiry.groups.{$rule['group']}");

        return $subscribed ? $group['subscriber_days'] : $group['free_days'];
    }
}
