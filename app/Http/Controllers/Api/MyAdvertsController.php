<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\UserAdvertInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "My adverts": every advert the signed-in account owns, with performance and expiry.
 */
class MyAdvertsController extends Controller
{
    private const STATES = ['active', 'expiring', 'expired', 'paused', 'pending', 'sold', 'rejected'];

    private const SORTS = ['expiry', 'newest', 'views'];

    public function __construct(private UserAdvertInventoryService $inventory) {}

    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', 'string', 'max:40'],
            'promotion' => ['nullable', Rule::in(['paid', 'featured', 'promoted', 'sponsored'])],
            'state' => ['nullable', Rule::in(self::STATES)],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $all = $this->inventory->forCustomer($this->customer())->all();
        $summary = $this->inventory->summary($all);
        $typeCounts = $all->countBy('type');

        $rows = $all
            ->when($request->query('type'), fn ($c, $type) => $c->where('type', $type))
            ->when($request->query('promotion'), fn ($c, $promotion) => $c->filter(fn ($r) => ($r['promotion_tier'] ?? null) === $promotion))
            ->when($request->query('state'), function ($c, $state) {
                return $state === 'expiring' ? $c->where('expiring_soon', true) : $c->where('state', $state);
            })
            ->when($request->query('q'), fn ($c, $q) => $c->filter(fn ($r) => stripos((string) $r['title'], $q) !== false));

        $rows = match ($request->query('sort', 'expiry')) {
            'newest' => $rows->sortByDesc('created_at'),
            'views' => $rows->sortByDesc(fn ($r) => $r['stats']['views'] ?? -1),
            // Needs attention first (expiring, awaiting payment, expired), then soonest to expire
            default => $rows->sortBy(fn ($r) => [
                $this->attentionRank($r),
                $r['days_left'] ?? $r['promotion']['days_left'] ?? PHP_INT_MAX,
                -strtotime((string) $r['created_at']),
            ]),
        };

        $perPage = (int) $request->query('per_page', 20);
        $page = (int) $request->query('page', 1);

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $summary,
                'types' => collect(UserAdvertInventoryService::types())
                    ->map(fn ($t) => $t + ['count' => (int) ($typeCounts[$t['key']] ?? 0)])
                    ->filter(fn ($t) => $t['count'] > 0)
                    ->values(),
                'items' => $rows->values()->forPage($page, $perPage)->values(),
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $rows->count(),
                    'last_page' => max(1, (int) ceil($rows->count() / $perPage)),
                ],
                'expiring_days' => UserAdvertInventoryService::EXPIRING_DAYS,
            ],
        ]);
    }

    public function editLegacy(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['title' => 'required|string|max:255', 'description' => 'nullable|string|max:10000']);
        abort_unless($this->inventory->forCustomer($this->customer())->editLegacyClassified($id, $data), 404);
        return response()->json(['success' => true]);
    }

    private function attentionRank(array $row): int
    {
        if ($row['expiring_soon']) {
            return 0;
        }

        return match ($row['state']) {
            'pending' => 1,
            'expired' => 2,
            'active' => 3,
            'paused' => 4,
            default => 5,
        };
    }

    public function updateStatus(Request $request, string $type, string $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['pause', 'activate', 'renew'])]]);

        $customer = $this->customer();
        $scoped = $this->inventory->forCustomer($customer);
        $result = $data['action'] === 'renew'
            ? $scoped->renew($customer, $type, $id)
            : $scoped->setPaused($type, $id, $data['action'] === 'pause');

        return response()->json(['success' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }
}
