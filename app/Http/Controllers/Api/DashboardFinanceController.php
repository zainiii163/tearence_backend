<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessAdBudget;
use App\Models\BusinessFinanceEntry;
use App\Models\Customer;
use App\Services\BusinessFinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Account finances on the user dashboard: summary, manual entries, ad budget,
 * and sold / bought-for-resale tracking on property and vehicle listings.
 */
class DashboardFinanceController extends Controller
{
    public function __construct(private BusinessFinanceService $finance) {}

    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function show(Request $request): JsonResponse
    {
        $request->validate([
            'category' => ['nullable', 'string', 'max:64'],
            'period' => ['nullable', Rule::in(BusinessFinanceService::PERIODS)],
        ]);

        $data = $this->finance
            ->forCustomer($this->customer())
            ->build($request->query('category'), $request->query('period'));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function entries(Request $request): JsonResponse
    {
        $entries = BusinessFinanceEntry::query()
            ->where('customer_id', $this->customer()->customer_id)
            ->when($request->query('type'), fn ($q, $type) => $q->where('entry_type', $type))
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', 20), 100));

        return response()->json(['success' => true, 'data' => $entries]);
    }

    public function storeEntry(Request $request): JsonResponse
    {
        $customer = $this->customer();
        $data = $this->validateEntry($request);
        $data['customer_id'] = $customer->customer_id;
        $data['category_key'] = $this->finance->forCustomer($customer)->resolveCategory($request->input('category_key'));

        $entry = BusinessFinanceEntry::create($data);

        return response()->json(['success' => true, 'data' => $entry], 201);
    }

    public function updateEntry(Request $request, int $id): JsonResponse
    {
        $entry = $this->ownedEntry($id);
        $entry->update($this->validateEntry($request));

        return response()->json(['success' => true, 'data' => $entry->fresh()]);
    }

    public function destroyEntry(int $id): JsonResponse
    {
        $this->ownedEntry($id)->delete();

        return response()->json(['success' => true]);
    }

    public function updateBudget(Request $request): JsonResponse
    {
        $customer = $this->customer();
        $data = $request->validate([
            'monthly_amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'currency' => ['nullable', 'string', 'size:3'],
            'category_key' => ['nullable', 'string', 'max:64'],
        ]);

        $category = $this->finance->forCustomer($customer)->resolveCategory($data['category_key'] ?? null);

        $budget = BusinessAdBudget::updateOrCreate(
            ['customer_id' => $customer->customer_id, 'category_key' => $category],
            [
                'monthly_amount' => $data['monthly_amount'],
                'currency' => strtoupper($data['currency'] ?? 'USD'),
            ]
        );

        return response()->json(['success' => true, 'data' => $budget]);
    }

    /**
     * Record sale status and resale purchase details on the owner's own property or vehicle.
     */
    public function updateStock(Request $request, string $type, int $id): JsonResponse
    {
        $table = BusinessFinanceService::STOCK_TABLES[$type] ?? null;
        abort_unless($table && $this->finance->hasStockColumns($table), 404, 'Listing type not tracked');

        $data = $request->validate([
            'sale_status' => ['required', Rule::in(['available', 'under_offer', 'sold', 'let'])],
            'sold_price' => ['nullable', 'numeric', 'min:0', 'required_if:sale_status,sold'],
            'sold_at' => ['nullable', 'date', 'before_or_equal:today', 'required_if:sale_status,sold'],
            'acquired_for_resale' => ['boolean'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'required_if:acquired_for_resale,true'],
            'purchased_at' => ['nullable', 'date', 'before_or_equal:today', 'required_if:acquired_for_resale,true'],
        ]);

        $query = DB::table($table)->where('id', $id)->where('user_id', $this->customer()->customer_id);
        abort_unless($query->exists(), 404, 'Listing not found');

        $isClosed = in_array($data['sale_status'], ['sold', 'let'], true);
        $resale = (bool) ($data['acquired_for_resale'] ?? false);

        $query->update([
            'sale_status' => $data['sale_status'],
            'sold_price' => $isClosed ? ($data['sold_price'] ?? null) : null,
            'sold_at' => $isClosed ? ($data['sold_at'] ?? now()->toDateString()) : null,
            'acquired_for_resale' => $resale,
            'purchase_price' => $resale ? ($data['purchase_price'] ?? null) : null,
            'purchased_at' => $resale ? ($data['purchased_at'] ?? null) : null,
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }

    private function validateEntry(Request $request): array
    {
        $data = $request->validate([
            'entry_type' => ['required', Rule::in(BusinessFinanceEntry::TYPES)],
            'label' => ['required', 'string', 'max:255'],
            'group' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'currency' => ['nullable', 'string', 'size:3'],
            'occurred_on' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['currency'] = strtoupper($data['currency'] ?? '') ?: 'USD';

        return $data;
    }

    private function ownedEntry(int $id): BusinessFinanceEntry
    {
        return BusinessFinanceEntry::where('customer_id', $this->customer()->customer_id)->findOrFail($id);
    }
}
