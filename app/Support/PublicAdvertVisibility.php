<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/** Shared by public APIs, initial HTML and sitemaps; owner dashboards use their own queries. */
class PublicAdvertVisibility
{
    public static function apply(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();
        foreach (['expired_at', 'sold_at'] as $column) {
            if (Schema::hasColumn($table, $column)) { $query->whereNull($table.'.'.$column); }
        }
        if (Schema::hasColumn($table, 'expires_at')) {
            $query->where(fn ($q) => $q->whereNull($table.'.expires_at')->orWhere($table.'.expires_at', '>', now()));
        }
        if (Schema::hasColumn($table, 'sale_status')) {
            $query->where(fn ($q) => $q->whereNull($table.'.sale_status')->orWhereNotIn($table.'.sale_status', ['sold', 'rented', 'unavailable']));
        }
        return $query;
    }
}
