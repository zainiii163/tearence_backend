<?php

namespace App\Http\Controllers\Api;

use App\Helpers\CommunityAuthHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\RecordsCategoryMoneyFlow;
use App\Http\Controllers\Concerns\VerifiesClientPayments;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\ServicePackage;
use App\Models\ServiceReview;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ServiceOrderController extends Controller
{
    use VerifiesClientPayments;
    use RecordsCategoryMoneyFlow;

    /** Ledger status while WWA holds a paid order's money until the work is completed. */
    private const FLOW_HELD = 'held';

    private const FLOW_REFUNDED = 'refunded';

    /** Days the buyer has to confirm before the provider is paid automatically. */
    public const AUTO_RELEASE_DAYS = 3;

    public function index(Request $request): JsonResponse
    {
        $query = ServiceOrder::with(['service', 'buyer', 'seller', 'package']);

        // Only the caller's own orders: as buyer (customer_id) and/or as seller (users.user_id)
        $sellerId = $this->sellerUserId();
        if ($request->type === 'buyer') {
            $query->where('buyer_id', Auth::id());
        } elseif ($request->type === 'seller') {
            $query->where('seller_id', $sellerId ?? 0);
        } else {
            $query->where(function ($q) use ($sellerId) {
                $q->where('buyer_id', Auth::id())->orWhere('seller_id', $sellerId ?? 0);
            });
        }

        // Filter by status
        if ($request->status) {
            $query->byStatus($request->status);
        }

        $orders = $query->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 10);

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'service_id' => 'required|exists:services,id',
            'package_id' => 'nullable|exists:service_packages,id',
            'requirements' => 'required',
            'buyer_notes' => 'nullable|string',
        ]);

        $service = Service::findOrFail($request->service_id);

        if ((int) $service->user_id === (int) $this->sellerUserId()) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot order your own service',
            ], 400);
        }

        if ($service->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'This service is not available for purchase',
            ], 400);
        }

        $requirements = $request->requirements;
        if (is_string($requirements)) {
            $requirements = ['brief' => $requirements];
        }
        if (! is_array($requirements) || count($requirements) === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide order requirements',
            ], 422);
        }

        // Checkout always charges USD. Providers also quote a local price, kept for reference.
        $package = null;
        $localPrice = (float) ($service->starting_price ?? 0);
        $totalPrice = $this->usdPrice($service->starting_price_usd, $service->currency, $service->starting_price);

        if ($request->package_id) {
            $package = ServicePackage::findOrFail($request->package_id);
            if ($package->service_id !== $service->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid package for this service',
                ], 400);
            }
            $localPrice = (float) $package->price;
            $totalPrice = $this->usdPrice($package->price_usd, $package->currency ?: $service->currency, $package->price);
        }

        if ($totalPrice <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'This service has no USD price yet. Ask the provider to add one.',
            ], 400);
        }

        DB::beginTransaction();
        try {
            $fee = \App\Helpers\PlatformFeeHelper::split($totalPrice, 'services');

            $order = ServiceOrder::create([
                'service_id' => $service->id,
                'buyer_id' => Auth::id(),
                'seller_id' => $service->user_id,
                'package_id' => $request->package_id,
                'requirements' => $requirements,
                'total_price' => $totalPrice,
                'local_price' => $localPrice,
                'local_currency' => strtoupper((string) ($service->currency ?: 'USD')),
                'fee_percent' => $fee['fee_percent'],
                'platform_fee' => $fee['platform_fee'],
                'seller_amount' => $fee['seller_amount'],
                'delivery_time' => $package->delivery_time ?? $service->delivery_time,
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'buyer_notes' => $request->buyer_notes,
            ]);

            if (method_exists($service, 'incrementEnquiries')) {
                $service->incrementEnquiries();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Order created. Complete payment to notify the seller.',
                'data' => $order->load(['service', 'buyer', 'seller', 'package']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to place order',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function confirmPayment(Request $request, ServiceOrder $order): JsonResponse
    {
        if ((int) $order->buyer_id !== (int) Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($order->payment_status === 'paid') {
            return response()->json([
                'success' => true,
                'message' => 'Order already paid',
                'data' => $order->load(['service', 'buyer', 'seller', 'package']),
            ]);
        }

        $request->validate([
            'payment_id' => 'required|string|max:191',
            'payment_method' => 'required|in:paypal,stripe,crypto',
        ]);

        $verified = $this->verifyClientPaymentOrFail(
            $request,
            (float) $order->total_price,
            'service_order',
            $order->id
        );
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        $order->payment_status = 'paid';
        $order->payment_method = $request->payment_method;
        $order->payment_id = $verified['payment_id'];
        $order->paid_at = now();
        $order->save();

        $this->recordMarketplaceSaleMoneyFlow(
            'service_order',
            (float) $order->total_price,
            (float) ($order->platform_fee ?? 0),
            (float) ($order->seller_amount ?? 0),
            'service_order',
            $order->id,
            $verified['payment_id'],
            (int) $order->buyer_id,
            $order->seller_id ? (int) $order->seller_id : null,
            'USD',
            'Service order payment',
            self::FLOW_HELD
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment confirmed. The seller can now start your order.',
            'data' => $order->load(['service', 'buyer', 'seller', 'package']),
        ]);
    }

    public function show(ServiceOrder $order): JsonResponse
    {
        if ((int) $order->buyer_id !== (int) Auth::id() && ! $this->isSeller($order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $order->load(['service', 'buyer', 'seller', 'package', 'review']);

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    /** Generic status change: runs the same checks as accept / complete / reject. */
    public function updateStatus(Request $request, ServiceOrder $order): JsonResponse
    {
        $request->validate([
            'status' => 'required|in:in_progress,completed,cancelled',
            'seller_notes' => 'nullable|string',
        ]);

        return match ($request->status) {
            'in_progress' => $this->acceptOrder($order),
            'completed' => $this->completeOrder($order),
            default => $this->rejectOrder($request->merge(['seller_notes' => $request->seller_notes ?: 'Cancelled by the seller']), $order),
        };
    }

    public function acceptOrder(ServiceOrder $order): JsonResponse
    {
        if (! $this->isSeller($order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($order->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be accepted',
            ], 400);
        }

        if (($order->payment_status ?? 'unpaid') !== 'paid') {
            return response()->json([
                'success' => false,
                'message' => 'Order must be paid before it can be accepted',
            ], 400);
        }

        $order->status = 'in_progress';
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Order accepted successfully',
            'data' => $order,
        ]);
    }

    public function rejectOrder(Request $request, ServiceOrder $order): JsonResponse
    {
        if (! $this->isSeller($order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if (! in_array($order->status, ['pending', 'in_progress'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be rejected',
            ], 400);
        }

        $request->validate([
            'seller_notes' => 'required|string',
        ]);

        $order->status = 'cancelled';
        $order->seller_notes = $request->seller_notes;
        $order->cancelled_at = now();
        if ($order->payment_status === 'paid') {
            $order->refund_amount = $order->total_price;
            $this->moneyFlow()->setSourceStatus('service_order', $order->id, self::FLOW_REFUNDED);
        }
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Order rejected successfully',
            'data' => $order,
        ]);
    }

    public function completeOrder(ServiceOrder $order): JsonResponse
    {
        if (! $this->isSeller($order)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($order->status !== 'in_progress') {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be completed',
            ], 400);
        }

        if ($order->delivered_at) {
            return response()->json([
                'success' => true,
                'message' => 'Already marked as delivered. Waiting for the buyer to confirm.',
                'data' => $order,
            ]);
        }

        // The provider only marks the work delivered. The money stays held until the buyer
        // confirms, or it is released automatically after the review window.
        $order->delivered_at = now();
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Marked as delivered. You are paid once the buyer confirms, or automatically after '
                .self::AUTO_RELEASE_DAYS.' days.',
            'data' => $order,
        ]);
    }

    public function confirmDelivery(ServiceOrder $order): JsonResponse
    {
        if ((int) $order->buyer_id !== (int) Auth::id()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if ($order->status !== 'in_progress' || ! $order->delivered_at) {
            return response()->json([
                'success' => false,
                'message' => 'The provider has not marked this order as delivered yet',
            ], 400);
        }

        $this->releaseOrder($order);

        return response()->json([
            'success' => true,
            'message' => 'Thank you. The provider has been paid.',
            'data' => $order->fresh(),
        ]);
    }

    /** Mark the order completed and release the held money to the provider's earnings. */
    public function releaseOrder(ServiceOrder $order): void
    {
        $order->status = 'completed';
        $order->completed_at = now();
        $order->save();

        $this->moneyFlow()->setSourceStatus('service_order', $order->id, 'completed');
    }

    /** Positive USD price: the provider's USD quote, or the plain price when the service is in USD. */
    private function usdPrice(mixed $usd, ?string $currency, mixed $plain): float
    {
        if ($usd !== null && (float) $usd > 0) {
            return round((float) $usd, 2);
        }

        return strtoupper((string) $currency) === 'USD' ? round((float) $plain, 2) : 0.0;
    }

    public function requestRefund(Request $request, ServiceOrder $order): JsonResponse
    {
        if ((int) $order->buyer_id !== (int) Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if (!in_array($order->status, ['pending', 'in_progress'])) {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be refunded',
            ], 400);
        }

        $request->validate([
            'reason' => 'required|string',
        ]);

        $order->status = 'refunded';
        $order->refund_amount = $order->total_price;
        $order->buyer_notes = $request->reason;
        $order->cancelled_at = now();
        $order->save();

        $this->moneyFlow()->setSourceStatus('service_order', $order->id, self::FLOW_REFUNDED);

        return response()->json([
            'success' => true,
            'message' => 'Refund requested successfully',
            'data' => $order,
        ]);
    }

    public function addReview(Request $request, ServiceOrder $order): JsonResponse
    {
        if ($order->buyer_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if (!$order->canBeReviewed()) {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be reviewed',
            ], 400);
        }

        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'required|string',
        ]);

        $review = ServiceReview::create([
            'service_id' => $order->service_id,
            'order_id' => $order->id,
            'buyer_id' => Auth::id(),
            'seller_id' => $order->seller_id,
            'rating' => $request->rating,
            'comment' => $request->comment,
        ]);

        // Update service rating
        $order->service->updateRating();

        return response()->json([
            'success' => true,
            'message' => 'Review added successfully',
            'data' => $review,
        ], 201);
    }

    public function getSellerOrders(Request $request): JsonResponse
    {
        $orders = ServiceOrder::with(['service', 'buyer', 'package'])
            ->where('seller_id', $this->sellerUserId() ?? 0)
            ->when($request->status, function ($query, $status) {
                $query->byStatus($status);
            })
            ->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 10);

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    public function getBuyerOrders(Request $request): JsonResponse
    {
        $orders = ServiceOrder::with(['service', 'seller', 'package'])
            ->where('buyer_id', Auth::id())
            ->when($request->status, function ($query, $status) {
                $query->byStatus($status);
            })
            ->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 10);

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    /** Freelancer order counts and money: paid orders, WWA's fee, what is held and what has been earned. */
    public function getOrderStats(): JsonResponse
    {
        $orders = fn () => ServiceOrder::where('seller_id', $this->sellerUserId() ?? 0);
        $paid = fn () => $orders()->where('payment_status', 'paid');
        $completed = fn () => $paid()->byStatus('completed');
        $inWork = fn () => $paid()->whereIn('status', ['pending', 'in_progress']);

        $stats = [
            'total_orders' => $orders()->count(),
            'pending_orders' => $orders()->byStatus('pending')->count(),
            'awaiting_payment' => $orders()->byStatus('pending')->where('payment_status', '!=', 'paid')->count(),
            'in_progress_orders' => $orders()->byStatus('in_progress')->count(),
            'completed_orders' => $orders()->byStatus('completed')->count(),
            'cancelled_orders' => $orders()->whereIn('status', ['cancelled', 'refunded'])->count(),
            'fee_percent' => \App\Helpers\PlatformFeeHelper::percent('services'),
            'gross_sales' => round((float) $completed()->sum('total_price'), 2),
            'platform_fees' => round((float) $completed()->sum('platform_fee'), 2),
            'total_earnings' => round((float) $completed()->sum('seller_amount'), 2),
            'held_orders' => $inWork()->count(),
            'held_earnings' => round((float) $inWork()->sum('seller_amount'), 2),
            // kept for older dashboards: value of work in progress before the fee
            'pending_earnings' => round((float) $inWork()->sum('total_price'), 2),
        ];

        return response()->json([
            'success' => true,
            'data' => $stats,
        ]);
    }

    /** Services and service_orders.seller_id are keyed by users.user_id, not the JWT customer id. */
    private function sellerUserId(): ?int
    {
        return CommunityAuthHelper::usersUserId(Auth::user(), false);
    }

    private function isSeller(ServiceOrder $order): bool
    {
        $sellerId = $this->sellerUserId();

        return $sellerId !== null && (int) $order->seller_id === $sellerId;
    }
}
