<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Put eligible paid placements ahead of free results before pagination. */
class PaidAdvertOrder
{
    private static array $schema = [];

    public static function condition(Builder $query): string
    {
        $table = $query->getModel()->getTable();
        $connection = $query->getModel()->getConnection();
        $key = $connection->getName().':'.$connection->getDatabaseName().':'.$table;
        $columns = self::$schema[$key] ??= $connection->getSchemaBuilder()->getColumnListing($table);
        $grammar = $connection->getQueryGrammar();
        $column = fn ($name) => $grammar->wrap($table.'.'.$name);
        $choices = [];
        foreach (['featured', 'promoted', 'sponsored', 'top_of_category', 'premium'] as $type) {
            if (! in_array('is_'.$type, $columns, true)) {
                continue;
            }
            $clause = $column('is_'.$type).' = 1';
            foreach ([$type.'_until', $type.'_expires_at'] as $expiry) {
                if (! in_array($expiry, $columns, true)) {
                    continue;
                }
                $date = $column($expiry);
                $clause .= " AND ($date IS NULL OR $date > CURRENT_TIMESTAMP)";
            }
            $choices[] = '('.$clause.')';
        }
        foreach (['advert_type', 'promotion_type', 'promotion_tier', 'promotion_plan', 'upsell_tier'] as $field) {
            if (! in_array($field, $columns, true)) {
                continue;
            }
            $clause = $column($field)." IN ('paid','promoted','featured','sponsored','top_category','network_boost','network_wide','network_wide_boost','promoted_basic','promoted_plus','promoted_premium')";
            foreach (['promotion_expires_at', 'promotion_end', 'promotion_end_date', 'promotion_expires'] as $expiry) {
                if (in_array($expiry, $columns, true)) {
                    $clause .= ' AND ('.$column($expiry).' IS NULL OR '.$column($expiry).' > CURRENT_TIMESTAMP)';
                }
            }
            foreach (['featured', 'promoted', 'sponsored'] as $tier) {
                foreach ([$tier.'_until', $tier.'_expires_at'] as $expiry) {
                    if (! in_array($expiry, $columns, true)) {
                        continue;
                    }
                    $date = $column($expiry);
                    $clause .= ' AND ('.$column($field)." != '$tier' OR $date IS NULL OR $date > CURRENT_TIMESTAMP)";
                }
            }
            $choices[] = '('.$clause.')';
        }
        if (! $choices) {
            return '0 = 1';
        }
        $condition = '('.implode(' OR ', $choices).')';
        foreach (['payment_status'] as $field) {
            if (in_array($field, $columns, true)) {
                $condition .= ' AND '.$column($field)." IN ('paid','completed','succeeded','confirmed','approved')";
            }
        }
        foreach (['expires_at', 'expired_at'] as $field) {
            if (! in_array($field, $columns, true)) {
                continue;
            }
            $date = $column($field);
            $condition .= $field === 'expired_at' ? " AND $date IS NULL" : " AND ($date IS NULL OR $date > CURRENT_TIMESTAMP)";
        }

        return '('.$condition.')';
    }

    public static function apply(Builder $query): Builder
    {
        $builder = $query->getQuery();
        $existing = $builder->orders ?? [];
        $builder->orders = [];
        $query->orderByRaw('CASE WHEN '.self::condition($query).' THEN 0 ELSE 1 END');
        $builder->orders = array_merge($builder->orders, $existing);

        return $query;
    }
}
