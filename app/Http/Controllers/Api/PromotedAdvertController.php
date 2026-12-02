<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\EnforcesListingPromoPayment;
use App\Models\PromotedAdvert;
use App\Models\PromotedAdvertCategory;
use App\Models\PromotedAdvertFavorite;
use App\Models\PromotedAdvertAnalytic;
use App\Services\CrossPromotionFeedService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PromotedAdvertController extends Controller
{
    use EnforcesListingPromoPayment;
    /**
     * Display a listing of promoted adverts.
     */
    public function index(Request $request): JsonResponse
    {
        $query = PromotedAdvert::active()->with(['category', 'user']);

        // Filters
        if ($request->has('category')) {
            $query->inCategory($request->category);
        }

        if ($request->has('country')) {
            $query->inCountry($request->country);
        }

        if ($request->has('advert_type')) {
            $query->ofType($request->advert_type);
        }

        if ($request->has('promotion_tier')) {
            $query->byTier($request->promotion_tier);
        }

        if ($request->has('featured')) {
            $query->featured();
        }

        if ($request->has('currently_promoted')) {
            $query->currentlyPromoted();
        }

        // Price range filter
        if ($request->has('min_price')) {
            $query->where('price', '>=', $request->min_price);
        }

        if ($request->has('max_price')) {
            $query->where('price', '<=', $request->max_price);
        }

        // Search
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('tagline', 'like', "%{$search}%");
            });
        }

        // Sorting
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');

        match($sortBy) {
            'trending' => $query->orderBy('views_count', $sortOrder),
            'views' => $query->orderBy('views_count', $sortOrder),
            'saves' => $query->orderBy('saves_count', $sortOrder),
            'price' => $query->orderBy('price', $sortOrder),
            'title' => $query->orderBy('title', $sortOrder),
            'created_at' => $query->orderBy('created_at', $sortOrder),
            default => $query->orderBy('created_at', 'desc'),
        };

        $promotedAdverts = $query->paginate(max(1, min(100, (int) $request->get('per_page', 12))));

        return response()->json([
            'success' => true,
            'data' => $promotedAdverts,
        ]);
    }

    /**
     * Store a newly created promoted advert.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'tagline' => 'nullable|string|max:80',
            'description' => 'required|string',
            'key_features' => 'nullable|array',
            'special_notes' => 'nullable|string',
            'advert_type' => 'required|in:product,service,property,vehicle,job,event,business,miscellaneous',
            'category_id' => 'nullable|exists:promoted_advert_categories,id',
            'country' => 'required|string|max:100',
            'city' => 'nullable|string|max:100',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'location_privacy' => 'in:exact,approximate',
            'price' => 'nullable|numeric|min:0',
            'currency' => 'string|size:3|alpha',
            'price_type' => 'in:fixed,negotiable,free',
            'condition' => 'nullable|in:new,used,not_applicable',
            'main_image' => 'required|string',
            'additional_images' => 'nullable|array|max:10',
            'video_link' => 'nullable|url',
            'seller_name' => 'required|string|max:255',
            'business_name' => 'nullable|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'required|email',
            'website' => 'nullable|url',
            'social_links' => 'nullable|array',
            'page_only' => 'sometimes|boolean',
            'promotion_tier' => 'required_unless:page_only,1,true|in:promoted_basic,promoted_plus,promoted_premium,network_wide_boost',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Set promotion price based on promo matrix (server-side)
        $data = $validator->validated();

        if (! empty($data['page_only'])) {
            return $this->storePageOnlyAdvert($data);
        }
        $tierKey = $this->resolveCanonicalPromoTier($data['promotion_tier'] ?? 'promoted_basic', 'promoted');
        $promoAmount = $this->resolvePromoAmountForTier($tierKey);
        $durationDays = $this->resolvePromoDurationDays($tierKey);

        $data['promotion_price'] = $promoAmount;
        $data['user_id'] = \App\Helpers\CommunityAuthHelper::usersUserId();
        $data['status'] = 'pending';
        $data['is_active'] = false;
        $data['approved_at'] = null;
        $data['promotion_start'] = now();
        $data['promotion_end'] = now()->addDays($durationDays);

        $promotedAdvert = PromotedAdvert::create($data);

        $customerId = $this->resolveAuthCustomerId() ?? (int) Auth::id();

        // Onboarding free-post credit activates without payment
        $creditUsed = $this->tryConsumePromoCredit(
            $request,
            $customerId,
            'promoted',
            'promoted_advert',
            $promotedAdvert->id,
            true
        );
        if ($creditUsed) {
            $days = (int) ($creditUsed['duration_days'] ?? $durationDays);
            $promotedAdvert->update([
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
                'promotion_price' => 0,
                'promotion_start' => now(),
                'promotion_end' => now()->addDays($days),
            ]);

            return response()->json([
                'success' => true,
                'payment_required' => false,
                'promo_credit_applied' => true,
                'promo_credits_remaining' => $creditUsed['quantity_remaining'] ?? null,
                'message' => 'Promoted advert activated with onboarding promo credit',
                'data' => $promotedAdvert->fresh()->load(['category', 'user']),
            ], 201);
        }

        if ($this->requestHasPaymentReference($request)) {
            $verified = $this->verifyPromoPayment($request, $promoAmount, 'promoted_advert', $promotedAdvert->id);
            if ($verified instanceof JsonResponse) {
                return $verified;
            }
            $promotedAdvert->update([
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'payment_required' => false,
                'message' => 'Promoted advert created and activated',
                'data' => $promotedAdvert->fresh()->load(['category', 'user']),
            ], 201);
        }

        return $this->paymentRequiredListingResponse(
            $promotedAdvert->load(['category', 'user']),
            $promoAmount,
            'promoted',
            'Payment required to activate this promoted advert.'
        );
    }

    /** Free adverts one business keeps on its business page. More need a boost. */
    public const FREE_PAGE_ADVERT_LIMIT = 6;

    /**
     * Free advert that shows only on the owner's business page (up to FREE_PAGE_ADVERT_LIMIT).
     * Stored as a draft so no site-wide list picks it up until it is boosted.
     */
    private function storePageOnlyAdvert(array $data): JsonResponse
    {
        $customerId = (int) Auth::id();
        // promoted_adverts.user_id points at users.user_id, which is not the customer id
        $userId = (int) (\App\Helpers\CommunityAuthHelper::usersUserId() ?? $customerId);
        $business = \App\Models\CustomerBusiness::where('customer_id', $customerId)
            ->orderByRaw('business_name = ? desc', [(string) ($data['business_name'] ?? '')])
            ->orderBy('id')
            ->first();

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Create your business page first to add free adverts to it.',
                'error' => ['code' => 'NO_BUSINESS_PAGE'],
            ], 422);
        }

        $user = Auth::user();
        $isStaff = $user && \App\Services\PostingGuard::isStaff($user);
        $used = PromotedAdvert::where('user_id', $userId)->where('page_only', true)->count();
        if (! $isStaff && $used >= self::FREE_PAGE_ADVERT_LIMIT) {
            return response()->json([
                'success' => false,
                'message' => 'You have used your '.self::FREE_PAGE_ADVERT_LIMIT.' free business page adverts. Boost one, or remove one, to add another.',
                'error' => ['code' => 'FREE_LIMIT_REACHED'],
            ], 422);
        }

        unset($data['page_only']);
        $data['promotion_tier'] = 'promoted_basic';
        $data['promotion_price'] = 0;
        $data['user_id'] = $userId;
        $data['business_name'] = $business->business_name;
        $data['status'] = 'draft';
        $data['is_active'] = false;
        $data['approved_at'] = now();
        $data['promotion_start'] = now();
        $data['promotion_end'] = null;

        $advert = PromotedAdvert::create($data);
        $advert->forceFill(['page_only' => true])->save();

        return response()->json([
            'success' => true,
            'payment_required' => false,
            'message' => 'Advert added to your business page.',
            'free_used' => $used + 1,
            'free_limit' => self::FREE_PAGE_ADVERT_LIMIT,
            'data' => $advert->fresh(),
        ], 201);
    }

    /**
     * Boost a free business page advert: it keeps showing on the page while the payment is pending,
     * and becomes a normal promoted advert (shown site-wide) once completePayment succeeds.
     */
    public function boost(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'promotion_tier' => 'required|in:promoted_basic,promoted_plus,promoted_premium,network_wide_boost',
        ]);

        $ownerIds = array_filter([(int) \App\Helpers\CommunityAuthHelper::usersUserId(null, false)]);
        $advert = PromotedAdvert::whereIn('user_id', $ownerIds)->where('page_only', true)->findOrFail($id);

        $tierKey = $this->resolveCanonicalPromoTier($validated['promotion_tier'], 'promoted');
        $amount = $this->resolvePromoAmountForTier($tierKey);
        $advert->update([
            'promotion_tier' => $validated['promotion_tier'],
            'promotion_price' => $amount,
        ]);

        return $this->paymentRequiredListingResponse(
            $advert->fresh(),
            $amount,
            'promoted',
            'Payment required to boost this advert.'
        );
    }

    /**
     * Confirm payment and activate a pending promoted advert.
     */
    public function completePayment(Request $request, string $id): JsonResponse
    {
        $promotedAdvert = PromotedAdvert::findOrFail($id);

        $ownerIds = array_filter([(int) \App\Helpers\CommunityAuthHelper::usersUserId(null, false)]);
        if (! in_array((int) $promotedAdvert->user_id, $ownerIds, true)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if ($promotedAdvert->is_active && $promotedAdvert->status === 'active') {
            return response()->json([
                'success' => true,
                'message' => 'Already active.',
                'data' => $promotedAdvert,
            ]);
        }

        $tierKey = $this->resolveCanonicalPromoTier($promotedAdvert->promotion_tier, 'promoted');
        $amount = (float) ($promotedAdvert->promotion_price ?: $this->resolvePromoAmountForTier($tierKey));

        $customerId = $this->resolveAuthCustomerId() ?? (int) Auth::id();
        $creditUsed = $this->tryConsumePromoCredit(
            $request,
            $customerId,
            'promoted',
            'promoted_advert',
            $promotedAdvert->id,
            true
        );
        if ($creditUsed) {
            $days = (int) ($creditUsed['duration_days'] ?? $this->resolvePromoDurationDays($tierKey));
            $promotedAdvert->update([
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
                'promotion_price' => 0,
                'promotion_start' => now(),
                'promotion_end' => now()->addDays($days),
            ]);

            return response()->json([
                'success' => true,
                'promo_credit_applied' => true,
                'message' => 'Promoted advert activated with onboarding promo credit.',
                'data' => $promotedAdvert->fresh()->load(['category', 'user']),
            ]);
        }

        $verified = $this->verifyPromoPayment($request, $amount, 'promoted_advert', $promotedAdvert->id);
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        $promotedAdvert->update([
            'status' => 'active',
            'is_active' => true,
            'approved_at' => now(),
            'promotion_start' => now(),
            'promotion_end' => now()->addDays($this->resolvePromoDurationDays($tierKey)),
        ]);
        if ($promotedAdvert->page_only) {
            $promotedAdvert->forceFill(['page_only' => false])->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment confirmed. Promoted advert is now live.',
            'data' => $promotedAdvert->fresh()->load(['category', 'user']),
        ]);
    }

    /**
     * Display the specified promoted advert.
     */
    public function show(string $slug): JsonResponse
    {
        $promotedAdvert = PromotedAdvert::with(['category', 'user', 'favorites'])
            ->where('slug', $slug)
            ->firstOrFail();

        // Increment views
        $promotedAdvert->incrementViews();

        return response()->json([
            'success' => true,
            'data' => $promotedAdvert,
        ]);
    }

    /**
     * Update the specified promoted advert.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $promotedAdvert = PromotedAdvert::where('user_id', (int) (\App\Helpers\CommunityAuthHelper::usersUserId(null, false) ?? 0))->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:255',
            'tagline' => 'nullable|string|max:80',
            'description' => 'sometimes|required|string',
            'key_features' => 'nullable|array',
            'special_notes' => 'nullable|string',
            'advert_type' => 'sometimes|required|in:product,service,property,vehicle,job,event,business,miscellaneous',
            'category_id' => 'nullable|exists:promoted_advert_categories,id',
            'country' => 'sometimes|required|string|max:100',
            'city' => 'nullable|string|max:100',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'location_privacy' => 'in:exact,approximate',
            'price' => 'nullable|numeric|min:0',
            'currency' => 'string|size:3|alpha',
            'price_type' => 'in:fixed,negotiable,free',
            'condition' => 'nullable|in:new,used,not_applicable',
            'main_image' => 'sometimes|required|string',
            'additional_images' => 'nullable|array|max:10',
            'video_link' => 'nullable|url',
            'seller_name' => 'sometimes|required|string|max:255',
            'business_name' => 'nullable|string|max:255',
            'phone' => 'sometimes|required|string|max:20',
            'email' => 'sometimes|required|email',
            'website' => 'nullable|url',
            'social_links' => 'nullable|array',
            'promotion_tier' => 'sometimes|required|in:promoted_basic,promoted_plus,promoted_premium,network_wide_boost',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        // Update promotion price if tier changed
        if (isset($data['promotion_tier'])) {
            $promotionPrices = [
                'promoted_basic' => 29.99,
                'promoted_plus' => 59.99,
                'promoted_premium' => 99.99,
                'network_wide_boost' => 199.99,
            ];
            $data['promotion_price'] = $promotionPrices[$data['promotion_tier']];
        }

        $promotedAdvert->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Promoted advert updated successfully',
            'data' => $promotedAdvert->load(['category', 'user']),
        ]);
    }

    /**
     * Remove the specified promoted advert.
     */
    public function destroy(int $id): JsonResponse
    {
        $promotedAdvert = PromotedAdvert::where('user_id', (int) (\App\Helpers\CommunityAuthHelper::usersUserId(null, false) ?? 0))->findOrFail($id);
        $promotedAdvert->delete();

        return response()->json([
            'success' => true,
            'message' => 'Promoted advert deleted successfully',
        ]);
    }

    /**
     * Cross-category promoted feed (vehicles, property, buy-sell, events, etc.)
     */
    public function siteFeed(Request $request, CrossPromotionFeedService $feed): JsonResponse
    {
        $result = $feed->feed('promoted', $request->only(['search', 'country', 'per_page', 'page']));

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    /**
     * Trending topics for public promoted page sidebar
     */
    public function trendingTopics(Request $request, CrossPromotionFeedService $feed): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $feed->trendingTopics('promoted', (int) $request->get('limit', 8)),
        ]);
    }

    /**
     * Get featured promoted adverts.
     */
    public function featured(): JsonResponse
    {
        $featuredAdverts = PromotedAdvert::active()
            ->featured()
            ->with(['category', 'user'])
            ->orderBy('is_featured', 'desc')
            ->orderBy('created_at', 'desc')
            ->limit(12)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $featuredAdverts,
        ]);
    }

    /**
     * Get most viewed promoted adverts.
     */
    public function mostViewed(): JsonResponse
    {
        $mostViewed = PromotedAdvert::active()
            ->mostViewed(12)
            ->with(['category', 'user'])
            ->get();

        return response()->json([
            'success' => true,
            'data' => $mostViewed,
        ]);
    }

    /**
     * Get most saved promoted adverts.
     */
    public function mostSaved(): JsonResponse
    {
        $mostSaved = PromotedAdvert::active()
            ->mostSaved(12)
            ->with(['category', 'user'])
            ->get();

        return response()->json([
            'success' => true,
            'data' => $mostSaved,
        ]);
    }

    /**
     * Get recent promoted adverts.
     */
    public function recent(): JsonResponse
    {
        $recent = PromotedAdvert::active()
            ->recent(12)
            ->with(['category', 'user'])
            ->get();

        return response()->json([
            'success' => true,
            'data' => $recent,
        ]);
    }

    /**
     * Track click on promoted advert.
     */
    public function trackClick(string $slug): JsonResponse
    {
        $promotedAdvert = PromotedAdvert::where('slug', $slug)->firstOrFail();
        $promotedAdvert->incrementClicks();

        return response()->json([
            'success' => true,
            'message' => 'Click tracked successfully',
        ]);
    }

    /**
     * Get promotion options with pricing.
     */
    public function promotionOptions(): JsonResponse
    {
        $promo = app(\App\Services\PromoPricingService::class);
        $options = $promo->allActivePlans()->map(function ($plan) {
            return [
                'tier' => $plan->slug,
                'name' => $plan->name,
                'price' => (float) $plan->price_usd,
                'currency' => 'USD',
                'duration_days' => (int) $plan->duration_days,
                'features' => $plan->features ?? [],
                'popular' => $plan->tier === 'featured',
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'data' => $options,
        ]);
    }

    /**
     * Get user's promoted adverts.
     */
    public function myAdverts(Request $request): JsonResponse
    {
        $myAdverts = PromotedAdvert::where('user_id', (int) (\App\Helpers\CommunityAuthHelper::usersUserId(null, false) ?? 0))
            ->with(['category'])
            ->orderBy('created_at', 'desc')
            ->paginate(max(1, min(100, (int) $request->get('per_page', 12))));

        return response()->json([
            'success' => true,
            'data' => $myAdverts,
        ]);
    }

    /**
     * Upload images for promoted advert.
     */
    public function uploadImages(Request $request): JsonResponse
    {
        // Handle both 'images' and 'images[]' field names
        $images = $request->file('images') ?: $request->file('images.');
        
        if (!$images) {
            return response()->json([
                'success' => false,
                'message' => 'No files found. Please select images to upload.',
                'errors' => [
                    'images' => ['The images field is required.']
                ],
            ], 422);
        }

        $validator = Validator::make(['images' => $images], [
            'images' => 'required|array|max:10',
            'images.*' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $errorMessages = [];
            
            foreach ($errors->all() as $error) {
                $errorMessages[] = $error;
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Validation failed: ' . implode(', ', $errorMessages),
                'errors' => $errors,
            ], 422);
        }

        $uploadedImages = [];

        foreach ($images as $index => $image) {
            try {
                $filename = time() . '_' . $index . '_' . uniqid() . '.' . $image->getClientOriginalExtension();
                $path = $image->storeAs('promoted-adverts', $filename, 'public');
                $uploadedImages[] = 'promoted-adverts/' . $filename;
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => "Failed to upload image at index {$index}: " . $e->getMessage(),
                    'errors' => [
                        "images.{$index}" => [$e->getMessage()]
                    ],
                ], 422);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Images uploaded successfully',
            'data' => [
                'images' => $uploadedImages,
            ],
        ]);
    }

    /**
     * Upload logo for promoted advert.
     */
    public function uploadLogo(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'logo' => 'required|image|mimes:jpeg,png,jpg,gif|max:1024',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $logo = $request->file('logo');
        $filename = time() . '_' . uniqid() . '.' . $logo->getClientOriginalExtension();
        $path = $logo->storeAs('promoted-adverts/logos', $filename, 'public');

        return response()->json([
            'success' => true,
            'message' => 'Logo uploaded successfully',
            'data' => [
                'logo' => 'promoted-adverts/logos/' . $filename,
            ],
        ]);
    }

    /**
     * Toggle favorite status.
     */
    public function toggleFavorite(int $id): JsonResponse
    {
        $promotedAdvert = PromotedAdvert::findOrFail($id);
        $user = Auth::user();

        $favorite = PromotedAdvertFavorite::where('promoted_advert_id', $id)
            ->where('user_id', $user->id)
            ->first();

        if ($favorite) {
            $favorite->delete();
            $promotedAdvert->decrement('saves_count');
            $favorited = false;
        } else {
            PromotedAdvertFavorite::create([
                'promoted_advert_id' => $id,
                'user_id' => $user->id,
            ]);
            $promotedAdvert->incrementSaves();
            $favorited = true;
        }

        return response()->json([
            'success' => true,
            'message' => $favorited ? 'Added to favorites' : 'Removed from favorites',
            'data' => [
                'favorited' => $favorited,
            ],
        ]);
    }

    /**
     * Get promoted adverts statistics.
     */
    public function statistics(): JsonResponse
    {
        try {
            $totalActive = PromotedAdvert::active()->count();
            $totalViews = PromotedAdvert::active()->sum('views_count');
            $totalSaves = PromotedAdvert::active()->sum('saves_count');
            $totalClicks = PromotedAdvert::active()->sum('clicks_count');
            $totalCategories = PromotedAdvertCategory::active()->count();
            $totalCountries = PromotedAdvert::active()->distinct('country')->count('country');

            return response()->json([
                'success' => true,
                'data' => [
                    'total_active_adverts' => $totalActive ?? 0,
                    'total_views' => $totalViews ?? 0,
                    'total_saves' => $totalSaves ?? 0,
                    'total_clicks' => $totalClicks ?? 0,
                    'total_categories' => $totalCategories ?? 0,
                    'total_countries' => $totalCountries ?? 0,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => true,
                'data' => [
                    'total_active_adverts' => 0,
                    'total_views' => 0,
                    'total_saves' => 0,
                    'total_clicks' => 0,
                    'total_categories' => 0,
                    'total_countries' => 0,
                ],
            ]);
        }
    }

    /**
     * Get live activity feed.
     */
    public function liveActivity(): JsonResponse
    {
        try {
            // Get recent analytics events
            $recentActivities = PromotedAdvertAnalytic::with(['promotedAdvert'])
                ->orderBy('created_at', 'desc')
                ->limit(20)
                ->get()
                ->map(function ($analytic) {
                    $advert = $analytic->promotedAdvert;
                    return [
                        'id' => $analytic->id,
                        'event_type' => $analytic->event_type,
                        'country' => $analytic->country,
                        'city' => $analytic->city,
                        'advert_title' => $advert ? $advert->title : 'Unknown',
                        'advert_slug' => $advert ? $advert->slug : null,
                        'created_at' => $analytic->created_at ? $analytic->created_at->diffForHumans() : null,
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $recentActivities,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => true,
                'data' => [],
            ]);
        }
    }

    /**
     * Get trending countries.
     */
    public function trendingCountries(): JsonResponse
    {
        $trendingCountries = PromotedAdvert::active()
            ->selectRaw('country, COUNT(*) as advert_count, SUM(views_count) as total_views')
            ->groupBy('country')
            ->orderBy('total_views', 'desc')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $trendingCountries,
        ]);
    }

    /**
     * Get trending categories.
     */
    public function trendingCategories(): JsonResponse
    {
        try {
            $trendingCategories = PromotedAdvertCategory::active()
                ->withCount(['promotedAdverts' => function ($query) {
                    $query->active();
                }])
                ->orderBy('promoted_adverts_count', 'desc')
                ->limit(12)
                ->get();

            return response()->json([
                'success' => true,
                'data' => $trendingCategories,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => true,
                'data' => [],
            ]);
        }
    }
}
