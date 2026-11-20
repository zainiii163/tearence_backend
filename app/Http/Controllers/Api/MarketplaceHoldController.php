<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceHold;
use App\Services\MarketplaceHoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Buyer side of "confirm receipt": the seller's payment is held until the buyer confirms,
 * reports a problem, or the review window passes.
 */
class MarketplaceHoldController extends Controller
{
    public function __construct(private MarketplaceHoldService $holds)
    {
    }

    /** The buyer's held / released sales, keyed by source so the purchase lists can attach them. */
    public function mine(): JsonResponse
    {
        if (! MarketplaceHoldService::available()) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $rows = MarketplaceHold::where('buyer_id', Auth::id())
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (MarketplaceHold $h) => [
                'id' => $h->id,
                'source_type' => $h->source_type,
                'source_id' => $h->source_id,
                'status' => $h->status,
                'release_at' => optional($h->release_at)->toIso8601String(),
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function confirm(int $id): JsonResponse
    {
        $hold = $this->ownHold($id);
        if (! $hold) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        if ($hold->status !== 'held') {
            return response()->json(['success' => false, 'message' => 'This sale can no longer be confirmed.'], 422);
        }

        $this->holds->confirm($hold);

        return response()->json(['success' => true, 'message' => 'Thank you. The seller has been paid.']);
    }

    public function dispute(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000']);

        $hold = $this->ownHold($id);
        if (! $hold) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        if ($hold->status !== 'held') {
            return response()->json(['success' => false, 'message' => 'This sale can no longer be reported.'], 422);
        }

        $this->holds->dispute($hold, $data['reason']);

        return response()->json(['success' => true, 'message' => 'Reported. The payment is paused while we look into it.']);
    }

    private function ownHold(int $id): ?MarketplaceHold
    {
        if (! Schema::hasTable('marketplace_holds')) {
            return null;
        }

        return MarketplaceHold::where('id', $id)->where('buyer_id', Auth::id())->first();
    }
}
