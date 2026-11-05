<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\VisaScholarship;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Visas & Scholarships: signed-in members only. Members' posts wait for admin approval.
 */
class VisaScholarshipController extends Controller
{
    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $this->customer();

        $query = VisaScholarship::approved();
        if (array_key_exists($kind = (string) $request->query('kind'), VisaScholarship::KINDS)) {
            $query->where('kind', $kind);
        }
        if ($country = trim((string) $request->query('country'))) {
            $query->where('country', $country);
        }
        if ($search = trim((string) $request->query('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('provider', 'like', "%{$search}%")
                    ->orWhere('country', 'like', "%{$search}%");
            });
        }

        $page = $query->orderByDesc('created_at')->paginate(min(48, max(1, (int) $request->query('per_page', 12))));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
            'can_submit' => CustomerBusiness::where('customer_id', $this->customer()->customer_id)->where('status', 'active')->exists(),
            'countries' => VisaScholarship::approved()->whereNotNull('country')
                ->distinct()->orderBy('country')->pluck('country'),
            'country_counts' => VisaScholarship::approved()->whereNotNull('country')->where('country', '!=', '')
                ->selectRaw('country, count(*) as total')->groupBy('country')->pluck('total', 'country'),
        ]);
    }

    /** The member's own posts, including ones still waiting for review. */
    public function mine(): JsonResponse
    {
        $customer = $this->customer();

        return response()->json([
            'success' => true,
            'data' => VisaScholarship::where('customer_id', $customer->customer_id)->orderByDesc('created_at')->get(),
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $customer = $this->customer();
        $post = VisaScholarship::find($id);
        $isOwner = $post && (int) $post->customer_id === (int) $customer->customer_id;
        if (! $post || ($post->status !== VisaScholarship::STATUS_APPROVED && ! $isOwner)) {
            return response()->json(['success' => false, 'message' => 'Not found.'], 404);
        }

        if (! $isOwner) {
            $post->increment('views_count');
        }

        return response()->json(['success' => true, 'data' => $post]);
    }

    public function store(Request $request): JsonResponse
    {
        $customer = $this->customer();
        abort_unless(CustomerBusiness::where('customer_id', $customer->customer_id)->where('status', 'active')->exists(), 403, 'Only business profiles can submit related services for WWA review.');

        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(VisaScholarship::KINDS))],
            'title' => ['required', 'string', 'max:200'],
            'country' => ['required', 'string', 'max:100'],
            'provider' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:10000'],
            'link_url' => ['required', 'url', 'regex:/^https?:\/\//i', 'max:500'],
            'deadline' => ['required_if:kind,scholarship', 'nullable', 'date', 'after_or_equal:today'],
            'image' => ['nullable', 'image', 'max:5120'],
        ]);

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('visas-scholarships', 'public');
        }

        $post = VisaScholarship::create($data + [
            'customer_id' => $customer->customer_id,
            'status' => VisaScholarship::STATUS_PENDING,
            'posted_by_admin' => false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Thanks. Your post will show once WWA has approved it.',
            'data' => $post,
        ], 201);
    }
}
