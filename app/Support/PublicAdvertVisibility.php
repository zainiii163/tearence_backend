<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Shared by public APIs, initial HTML and sitemaps; owner dashboards use their own queries. */
class PublicAdvertVisibility
{
    private static array $columns = [];
    public static function apply(Builder $query): Builder
    {
        $model = $query->getModel();
        $table = $model->getTable();
        $connection = $model->getConnection();
        $key = $connection->getName().':'.$connection->getDatabaseName().':'.$table;
        $columns = self::$columns[$key] ??= $connection->getSchemaBuilder()->getColumnListing($table);
        foreach (['expired_at', 'sold_at'] as $column) {
            if (in_array($column, $columns, true)) { $query->whereNull($table.'.'.$column); }
        }
        if (in_array('expires_at', $columns, true)) {
            $query->where(fn ($q) => $q->whereNull($table.'.expires_at')->orWhere($table.'.expires_at', '>', now()));
        }
        if (in_array('sale_status', $columns, true)) {
            $query->where(fn ($q) => $q->whereNull($table.'.sale_status')->orWhereNotIn($table.'.sale_status', ['sold', 'rented', 'unavailable']));
        }
        return $query;
    }
}
