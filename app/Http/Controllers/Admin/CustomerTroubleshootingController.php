<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoginLog;
use App\Models\PlatformActivityEvent;
use App\Services\Platform\AdminAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * Searchable customer support workspace. Reads only privacy-safe fields:
 * no passwords, tokens, OTPs, raw IPs, user agents, message bodies or payment
 * credentials are returned.
 */
class CustomerTroubleshootingController extends Controller
{
    public function search(Request $request, AdminAccessService $access): JsonResponse
    {
        if ($denied = $access->guard('sensitive', 'customer-troubleshooting.search', [
            'query_hash' => $request->filled('q') ? hash('sha256', strtolower(trim((string) $request->query('q')))) : null,
        ])) {
            return $denied;
        }

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $term = trim($validated['q']);
        $like = '%'.$term.'%';

        $customers = Customer::query()
            ->select([
                'customer_id', 'first_name', 'last_name', 'username', 'email', 'phone',
                'user_type', 'status', 'role', 'is_super_admin', 'kyc_status',
                'email_verified_at', 'phone_verified_at', 'created_at',
            ])
            ->where(function ($query) use ($like, $term) {
                $query->where('email', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('username', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", [$like]);

                if (ctype_digit($term)) {
                    $query->orWhere('customer_id', (int) $term);
                }
            })
            ->orderByDesc('customer_id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'status' => 'success',
            'data' => [
                'items' => collect($customers->items())->map(fn (Customer $customer) => [
                    'customer_id' => $customer->customer_id,
                    'name' => trim($customer->first_name.' '.$customer->last_name),
                    'username' => $customer->username,
                    'email' => $customer->email,
                    'mobile' => $this->maskMobile($customer->phone),
                    'account_type' => $customer->user_type,
                    'status' => $customer->status,
                    'role' => $customer->role,
                    'is_super_admin' => (bool) $customer->is_super_admin,
                    'verification' => [
                        'email' => (bool) $customer->email_verified_at,
                        'phone' => (bool) $customer->phone_verified_at,
                        'kyc_status' => $customer->kyc_status,
                    ],
                    'created_at' => optional($customer->created_at)->toIso8601String(),
                ])->values()->all(),
                'pagination' => [
                    'page' => $customers->currentPage(),
                    'per_page' => $customers->perPage(),
                    'total' => $customers->total(),
                ],
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function timeline(Request $request, int $customerId, AdminAccessService $access): JsonResponse
    {
        if ($denied = $access->guard('sensitive', 'customer-troubleshooting.timeline', [
            'target_customer_id' => $customerId,
        ])) {
            return $denied;
        }

        $customer = Customer::query()->find($customerId);
        if (! $customer) {
            return response()->json(['status' => 'error', 'message' => 'Customer not found.'], 404);
        }

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'event_type' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $from = ! empty($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : null;
        $to = ! empty($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : null;

        $timeline = app(\App\Services\Platform\CustomerTimelineService::class)->get($customer, $validated, $from, $to);

        return response()->json([
            'status' => 'success',
            'data' => [
                'customer' => [
                    'customer_id' => $customer->customer_id,
                    'name' => trim($customer->first_name.' '.$customer->last_name),
                    'email' => $customer->email,
                    'mobile' => $this->maskMobile($customer->phone),
                    'account_type' => $customer->user_type,
                    'status' => $customer->status,
                    'role' => $customer->role,
                    'created_at' => optional($customer->created_at)->toIso8601String(),
                ],
                'verification' => [
                    'email_verified' => (bool) $customer->email_verified_at,
                    'phone_verified' => (bool) $customer->phone_verified_at,
                    'kyc_status' => $customer->kyc_status,
                    'kyc_verified_at' => optional($customer->kyc_verified_at)->toIso8601String(),
                    'business_kyc_deadline_at' => optional($customer->business_kyc_deadline_at)->toIso8601String(),
                ],
                'failed_operations_count' => $timeline['failed_operations_count'],
                'items' => $timeline['items'],
                'pagination' => $timeline['pagination'],
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    private function maskMobile(?string $mobile): ?string
    {
        $mobile = trim((string) $mobile);
        if ($mobile === '') {
            return null;
        }

        if (strlen($mobile) <= 4) {
            return str_repeat('*', strlen($mobile));
        }

        return substr($mobile, 0, 3).str_repeat('*', max(2, strlen($mobile) - 5)).substr($mobile, -2);
    }
}
