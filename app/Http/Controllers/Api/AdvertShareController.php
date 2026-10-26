<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\UserAdvertInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Counts a share of any advert (share button on the advert page), for the owner's dashboard.
 */
class AdvertShareController extends Controller
{
    public function store(Request $request, string $type, string $id): JsonResponse
    {
        $source = UserAdvertInventoryService::sourceFor($type);
        if (! $source || ! Schema::hasTable($source['table']) || ! Schema::hasTable('advert_shares')) {
            return response()->json(['success' => false, 'message' => 'Unknown advert.'], 404);
        }
        if (! DB::table($source['table'])->where($source['pk'], $id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Unknown advert.'], 404);
        }

        $customerId = null;
        try {
            $user = auth('api')->user();
            $customerId = $user instanceof Customer ? $user->customer_id : null;
        } catch (Throwable) {
            // Guests can share too
        }

        DB::table('advert_shares')->insert([
            'advert_type' => $type,
            'advert_id' => $id,
            'channel' => mb_substr((string) $request->input('channel', ''), 0, 30) ?: null,
            'customer_id' => $customerId,
            'created_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }
}
