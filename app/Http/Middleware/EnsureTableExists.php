<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Old sections (campaigns, donors, affiliate programmes) whose tables were never created
 * on production answered with a 500 SQL error. Until a section is built, answer with an
 * empty list (reads) or a plain "not available" message instead.
 *
 * Usage: ->middleware('table.exists:campaign')
 */
class EnsureTableExists
{
    public function handle(Request $request, Closure $next, string $table)
    {
        $exists = Cache::remember('table_exists:'.$table, now()->addMinutes(10), fn () => Schema::hasTable($table));

        if ($exists) {
            return $next($request);
        }

        if ($request->isMethod('GET')) {
            return response()->json([
                'success' => true,
                'status' => 'Success',
                'message' => 'Nothing here yet.',
                'data' => [],
            ]);
        }

        return response()->json([
            'success' => false,
            'status' => 'Error',
            'message' => 'This section is not available yet.',
            'data' => null,
        ], 404);
    }
}
