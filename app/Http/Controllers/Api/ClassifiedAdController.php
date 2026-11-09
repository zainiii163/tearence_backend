<?php

namespace App\Http\Controllers\Api;

use App\Helpers\CommunityAuthHelper;
use App\Http\Controllers\Controller;
use App\Models\ClassifiedAd;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Classifieds board: small written notices, free for a few days, with optional pictures. */
class ClassifiedAdController extends Controller
{
    private function present(ClassifiedAd $ad): array
    {
        return [
            'id' => $ad->id,
            'title' => $ad->title,
            'body' => $ad->body,
            'category' => $ad->category,
            'category_label' => ClassifiedAd::CATEGORIES[$ad->category] ?? 'Other',
            'contact_name' => $ad->contact_name,
            'contact_email' => $ad->contact_email,
            'contact_phone' => $ad->contact_phone,
            'country' => $ad->country,
            'city' => $ad->city,
            'images' => $ad->images ?? [],
            'created_at' => optional($ad->created_at)->toIso8601String(),
            'expires_at' => optional($ad->expires_at)->toIso8601String(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $query = ClassifiedAd::live()->latest();

        if ($request->filled('category') && array_key_exists($request->category, ClassifiedAd::CATEGORIES)) {
            $query->where('category', $request->category);
        }
        if ($request->filled('country')) {
            $query->where('country', $request->country);
        }
        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($request->search)).'%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)->orWhere('body', 'like', $term));
        }

        $page = $query->paginate(min(60, max(10, (int) $request->get('per_page', 30))));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn ($ad) => $this->present($ad))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'categories' => ClassifiedAd::CATEGORIES,
        ])->header('Cache-Control', 'public, max-age=30');
    }

    public function mine(): JsonResponse
    {
        $user = CommunityAuthHelper::authUser();
        $ads = ClassifiedAd::where('customer_id', $user->customer_id)->where('status', '!=', 'removed')->latest()->get();

        return response()->json(['success' => true, 'data' => $ads->map(fn ($ad) => $this->present($ad) + ['status' => $ad->status])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|min:3|max:140',
            'body' => 'required|string|min:10|max:'.ClassifiedAd::MAX_BODY,
            'category' => ['required', Rule::in(array_keys(ClassifiedAd::CATEGORIES))],
            'contact_name' => 'required|string|max:100',
            'contact_email' => 'nullable|email|max:150|required_without:contact_phone',
            'contact_phone' => 'nullable|string|max:50|required_without:contact_email',
            'country' => 'required|string|max:100',
            'city' => 'nullable|string|max:100',
            'images' => 'nullable|array|max:'.ClassifiedAd::MAX_IMAGES,
            'images.*' => 'string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $user = CommunityAuthHelper::authUser();
        $data = $validator->validated();
        $data['customer_id'] = $user->customer_id;
        $data['status'] = 'active';
        $data['expires_at'] = now()->addDays(ClassifiedAd::FREE_DAYS);

        $ad = ClassifiedAd::create($data);

        return response()->json(['success' => true, 'message' => 'Your classified is posted.', 'data' => $this->present($ad)], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $user = CommunityAuthHelper::authUser();
        $ad = ClassifiedAd::where('customer_id', $user->customer_id)->findOrFail($id);
        $ad->update(['status' => 'removed']);

        return response()->json(['success' => true]);
    }
}
