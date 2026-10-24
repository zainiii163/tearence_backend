<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\DashboardPerformanceService;
use App\Services\UserAdvertInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard performance snapshot (live rings + weekly views) and "Mark as sold".
 */
class DashboardPerformanceController extends Controller
{
    public function __construct(
        private DashboardPerformanceService $performance,
        private UserAdvertInventoryService $inventory,
    ) {}

    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->performance->forCustomer($this->customer())->build(),
        ]);
    }

    /** Owner marks one of their adverts as sold for a price ("sold a bag for £10"). */
    public function markSold(Request $request, string $type, string $id): JsonResponse
    {
        $data = $request->validate([
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);

        if (! in_array($type, UserAdvertInventoryService::SELLABLE_TYPES, true)) {
            return response()->json(['success' => false, 'message' => 'This kind of advert cannot be marked as sold.'], 422);
        }

        $customer = $this->customer();
        $inventory = $this->inventory->forCustomer($customer);
        $row = $inventory->find($type, $id);
        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Advert not found.'], 404);
        }

        $currency = strtoupper($data['currency'] ?? $row['currency'] ?? 'GBP');
        $wasActive = $row['state'] === 'active';

        DB::transaction(function () use ($customer, $type, $id, $row, $data, $currency, $wasActive) {
            DB::table('advert_sales')->updateOrInsert(
                ['advert_type' => $type, 'advert_id' => (string) $id],
                [
                    'customer_id' => $customer->customer_id,
                    'title' => mb_substr((string) $row['title'], 0, 250),
                    'price' => $data['price'],
                    'currency' => $currency,
                    'sold_at' => now(),
                    'was_active' => $wasActive,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            // Property and vehicle listings carry their own sale fields (finances, stock)
            if (in_array($type, ['properties', 'vehicles'], true) && Schema::hasColumn($type, 'sale_status')) {
                DB::table($type)->where('id', $id)->update([
                    'sale_status' => 'sold',
                    'sold_price' => $data['price'],
                    'sold_at' => now()->toDateString(),
                ]);
            }
        });

        // A sold item should stop showing as available
        if ($wasActive && ($row['can_pause'] ?? false)) {
            $inventory->setPaused($type, (string) $id, true);
        }

        return response()->json(['success' => true, 'message' => 'Marked as sold.']);
    }

    /** Undo a "Mark as sold" made by mistake. */
    public function unmarkSold(string $type, string $id): JsonResponse
    {
        $customer = $this->customer();
        $sale = DB::table('advert_sales')
            ->where('customer_id', $customer->customer_id)
            ->where('advert_type', $type)->where('advert_id', $id)->first();
        if (! $sale) {
            return response()->json(['success' => false, 'message' => 'This advert is not marked as sold.'], 404);
        }

        DB::table('advert_sales')->where('id', $sale->id)->delete();
        if (in_array($type, ['properties', 'vehicles'], true) && Schema::hasColumn($type, 'sale_status')) {
            DB::table($type)->where('id', $id)->update(['sale_status' => 'available', 'sold_price' => null, 'sold_at' => null]);
        }
        if ($sale->was_active) {
            $this->inventory->forCustomer($customer)->setPaused($type, $id, false);
        }

        return response()->json(['success' => true, 'message' => 'Sale removed.']);
    }
}
