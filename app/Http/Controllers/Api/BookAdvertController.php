<?php

namespace App\Http\Controllers\Api;

use App\Helpers\CommunityAuthHelper;
use App\Helpers\PlatformFeeHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\RecordsCategoryMoneyFlow;
use App\Http\Controllers\Concerns\VerifiesClientPayments;
use App\Http\Requests\StoreBookRequest;
use App\Http\Requests\UpdateBookRequest;
use App\Models\Book;
use App\Models\BookAdvertPurchase;
use App\Models\AdPricingPlan;
use App\Mail\BookDownloadMail;
use App\Services\Books\EpubStamper;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BookAdvertController extends Controller
{
    use VerifiesClientPayments;
    use RecordsCategoryMoneyFlow;

    /**
     * Display a listing of books with filters and search.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Book::with(['user', 'author', 'upsells'])
            ->active()
            ->orderBy('created_at', 'desc');

        // Search by title or author
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('author_name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Filter by genre
        if ($request->filled('genre')) {
            $query->byGenre($request->input('genre'));
        }

        // Filter by country
        if ($request->filled('country')) {
            $query->byCountry($request->input('country'));
        }

        // Filter by book type
        if ($request->filled('book_type')) {
            $query->where('book_type', $request->input('book_type'));
        }

        // Filter by format
        if ($request->filled('format')) {
            $query->where('format', $request->input('format'));
        }

        // Filter by content kind (book, course, guide, manual)
        if ($request->filled('content_kind')) {
            $kinds = $request->input('content_kind');
            if (is_string($kinds) && str_contains($kinds, ',')) {
                $kinds = array_filter(array_map('trim', explode(',', $kinds)));
            }
            $query->ofKind($kinds);
        }

        // How it is sold: wwa, seller or advert (Clive, Dec 2026)
        if ($request->filled('sold_by') && Book::hasSoldByColumn()) {
            $soldBy = array_intersect(
                array_map('trim', explode(',', (string) $request->input('sold_by'))),
                array_keys(Book::SOLD_BY)
            );
            if ($soldBy) {
                $query->whereIn('sold_by', $soldBy);
            }
        }

        if ($request->boolean('courses_only')) {
            $query->coursesAndGuides();
        }

        if ($request->boolean('free_only')) {
            $query->where(function ($q) {
                $q->where('is_free', true)->orWhere('price', '<=', 0);
            });
        }

        // Filter by language
        if ($request->filled('language')) {
            $query->where('language', $request->input('language'));
        }

        // Price range
        if ($request->filled('min_price')) {
            $query->where('price', '>=', $request->input('min_price'));
        }
        if ($request->filled('max_price')) {
            $query->where('price', '<=', $request->input('max_price'));
        }

        // Verified authors only
        if ($request->boolean('verified_only')) {
            $query->where('verified_author', true);
        }

        // Promoted books
        if ($request->boolean('promoted_only')) {
            $query->promoted();
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        
        $allowedSorts = ['created_at', 'title', 'price', 'views_count', 'saves_count', 'rating'];
        if (in_array($sortBy, $allowedSorts)) {
            $query->orderBy($sortBy, $sortOrder);
        }

        // Pagination
        $perPage = $request->input('per_page', 12);
        \App\Support\PaidAdvertOrder::apply($query);
        $books = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $books,
            'filters' => [
                'genres' => Book::select('genre')->distinct()->whereNotNull('genre')->pluck('genre'),
                'countries' => Book::select('country')->distinct()->pluck('country'),
                'book_types' => Book::select('book_type')->distinct()->pluck('book_type'),
                'formats' => ['paperback', 'hardcover', 'ebook', 'audiobook'],
            ]
        ]);
    }

    /**
     * Store a newly created book.
     */
    public function store(StoreBookRequest $request): JsonResponse
    {
        try {
            DB::beginTransaction();

            $data = $request->validated();
            $data['slug'] = Str::slug($data['title']) . '-' . time();
            $ownerUserId = CommunityAuthHelper::usersUserId(null, true);
            if (!$ownerUserId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }
            $data['user_id'] = $ownerUserId;

            // Handle upsell selection
            $upsellPrice = 0;
            $advertType = 'standard';
            
            if ($request->filled('upsell_tier')) {
                $pricingPlan = AdPricingPlan::find($request->input('upsell_tier'));
                if ($pricingPlan) {
                    $upsellPrice = $pricingPlan->price;
                    $advertType = $pricingPlan->tier_type;
                    $data['pricing_plan_id'] = $pricingPlan->id;
                    $data['upsell_price'] = $upsellPrice;
                    $data['advert_type'] = $advertType;
                    $data['payment_status'] = 'pending';
                }
            }

            // Upsell maps to advert_type enum on books table (no is_promoted columns)
            if (!isset($data['advert_type'])) {
                $data['advert_type'] = $advertType;
            }

            // Handle file uploads
            if ($request->hasFile('cover_image')) {
                $data['cover_image'] = $request->file('cover_image')->store('books/covers', 'public');
            }

            if ($request->hasFile('author_photo')) {
                $data['author_photo'] = $request->file('author_photo')->store('books/authors', 'public');
            }

            // Handle multiple images
            if ($request->hasFile('additional_images')) {
                $images = [];
                foreach ($request->file('additional_images') as $image) {
                    $images[] = $image->store('books/additional', 'public');
                }
                $data['additional_images'] = $images;
            }

            // Handle sample files
            if ($request->hasFile('sample_files')) {
                $files = [];
                foreach ($request->file('sample_files') as $file) {
                    $files[] = [
                        'path' => $file->store('books/samples', 'public'),
                        'name' => $file->getClientOriginalName(),
                        'type' => $file->getClientOriginalExtension()
                    ];
                }
                $data['sample_files'] = $files;
            }

            if ($request->hasFile('digital_file')) {
                $data['digital_file'] = $request->file('digital_file')->store('books/digital', 'public');
            }

            // Free vs paid
            $price = isset($data['price']) ? (float) $data['price'] : 0;
            if ($request->boolean('is_free') || $price <= 0) {
                $data['price'] = 0;
                $data['is_free'] = true;
            } else {
                $data['is_free'] = false;
            }

            if (empty($data['content_kind'])) {
                $data['content_kind'] = 'book';
            }

            $data = self::filterBookTableAttributes($data);

            // User submissions await admin publication review
            $data['status'] = 'pending';

            $book = Book::create($data);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Submitted for publication. An admin will review your listing shortly.',
                'data' => $book->load(['user', 'author']),
                'payment_required' => $upsellPrice > 0,
                'payment_amount' => $upsellPrice
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create book. Please try again or contact support.',
            ], 500);
        }
    }

    /**
     * Display the specified book.
     */
    public function show($slug): JsonResponse
    {
        $book = Book::with(['user', 'author', 'upsells'])->active()
            ->where('slug', $slug)
            ->first();

        if (!$book) {
            return response()->json([
                'success' => false,
                'message' => 'Book not found'
            ], 404);
        }

        // Increment view count
        $book->incrementViews();

        $payload = $book->toArray();
        $payload['is_purchased'] = false;
        $payload['purchase'] = null;
        $payload['sold_by'] = $book->soldByType();
        $payload['seller'] = $book->sellerInfo();
        $payload['download_info'] = $this->downloadInfo($book);
        $payload['fee_percent'] = $book->soldByType() === 'advert' ? null : $book->feeSplit(100)['fee_percent'];

        $viewerId = null;
        try {
            if (request()->bearerToken()) {
                $viewerId = \Tymon\JWTAuth\Facades\JWTAuth::parseToken()->authenticate()?->getAuthIdentifier();
            }
        } catch (\Throwable $e) {
            $viewerId = null;
        }

        if ($viewerId && Schema::hasTable('book_advert_purchases')) {
            $owned = BookAdvertPurchase::where('customer_id', $viewerId)
                ->where('book_id', $book->id)
                ->where('payment_status', 'completed')
                ->latest('id')
                ->first();
            if ($owned) {
                $payload['is_purchased'] = true;
                $payload['purchase'] = [
                    'purchase_id' => $owned->id,
                    'format' => $owned->format,
                    'download_token' => $owned->isDownloadValid() ? $owned->download_token : null,
                    'download_url' => $owned->isDownloadValid()
                        ? url('/api/v1/books-adverts/purchases/download/'.$owned->download_token)
                        : null,
                    'expires_at' => $owned->download_token_expires_at,
                    'downloads_left' => $owned->downloadsLeft(),
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data' => $payload
        ]);
    }

    /**
     * Update the specified book.
     */
    public function update(UpdateBookRequest $request, Book $book): JsonResponse
    {
        if ($book->user_id !== $this->actorUsersUserId(false)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized'
            ], 403);
        }

        try {
            DB::beginTransaction();

            $data = $request->validated();

            // Update slug if title changed
            if (isset($data['title']) && $data['title'] !== $book->title) {
                $data['slug'] = Str::slug($data['title']) . '-' . time();
            }

            // Handle file uploads
            if ($request->hasFile('cover_image')) {
                $data['cover_image'] = $request->file('cover_image')->store('books/covers', 'public');
            }

            if ($request->hasFile('author_photo')) {
                $data['author_photo'] = $request->file('author_photo')->store('books/authors', 'public');
            }

            if ($request->hasFile('additional_images')) {
                $images = [];
                foreach ($request->file('additional_images') as $image) {
                    $images[] = $image->store('books/additional', 'public');
                }
                $data['additional_images'] = $images;
            }

            if ($request->hasFile('sample_files')) {
                $files = [];
                foreach ($request->file('sample_files') as $file) {
                    $files[] = [
                        'path' => $file->store('books/samples', 'public'),
                        'name' => $file->getClientOriginalName(),
                        'type' => $file->getClientOriginalExtension()
                    ];
                }
                $data['sample_files'] = $files;
            }

            if ($request->hasFile('digital_file')) {
                $data['digital_file'] = $request->file('digital_file')->store('books/digital', 'public');
            }

            if ($request->has('is_free') || $request->has('price')) {
                $price = isset($data['price']) ? (float) $data['price'] : (float) $book->price;
                if ($request->boolean('is_free') || $price <= 0) {
                    $data['price'] = 0;
                    $data['is_free'] = true;
                } else {
                    $data['is_free'] = false;
                }
            }

            $data = self::filterBookTableAttributes($data);

            $book->update($data);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Book updated successfully!',
                'data' => $book->fresh()->load(['user', 'author'])
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to update book: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified book.
     */
    public function destroy(Book $book): JsonResponse
    {
        if ($book->user_id !== $this->actorUsersUserId(false)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized'
            ], 403);
        }

        $book->delete();

        return response()->json([
            'success' => true,
            'message' => 'Book deleted successfully!'
        ]);
    }

    /**
     * Get user's books.
     */
    public function myBooks(): JsonResponse
    {
        $ownerUserId = $this->actorUsersUserId(false);
        if (!$ownerUserId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $books = Book::where('user_id', $ownerUserId)
            ->with(['author', 'upsells'])
            ->orderBy('created_at', 'desc')
            ->paginate(12);

        return response()->json([
            'success' => true,
            'data' => $books
        ]);
    }

    /**
     * Track a book view (public).
     */
    public function trackViews(Book $book): JsonResponse
    {
        $book->incrementViews();

        return response()->json([
            'success' => true,
            'message' => 'View tracked successfully',
            'data' => [
                'views_count' => $book->fresh()->views_count,
            ],
        ]);
    }

    /**
     * Save/bookmark a book.
     */
    public function saveBook(Book $book): JsonResponse
    {
        $user = Auth::user();
        $userId = $user->user_id ?? $user->id;

        if ($book->saves()->where('user_id', $userId)->exists()) {
            $book->saves()->where('user_id', $userId)->delete();
            $saved = false;
        } else {
            $book->saves()->create([
                'user_id' => $userId,
                'saved_at' => now(),
            ]);
            $saved = true;
        }

        $book->incrementSaves();

        return response()->json([
            'success' => true,
            'message' => $saved ? 'Book saved successfully!' : 'Book removed from saves',
            'saved' => $saved,
            'saves_count' => $book->saves_count
        ]);
    }

    /**
     * Get pricing plans for upsell tiers.
     */
    public function getPricingPlans(): JsonResponse
    {
        $plans = AdPricingPlan::where('advert_type', 'books')
            ->where('is_active', true)
            ->orderBy('price', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $plans
        ]);
    }

    /**
     * Get featured books for homepage.
     */
    public function getFeaturedBooks(): JsonResponse
    {
        $books = Book::with(['user', 'author'])
            ->active()
            ->promoted()
            ->orderBy('created_at', 'desc')
            ->limit(12)
            ->get();

        if ($books->isEmpty()) {
            $books = Book::with(['user', 'author'])
                ->active()
                ->orderBy('created_at', 'desc')
                ->limit(12)
                ->get();
        }

        return response()->json([
            'success' => true,
            'data' => $books
        ]);
    }

    /**
     * Get books by genre.
     */
    public function getBooksByGenre($genre): JsonResponse
    {
        $books = Book::with(['user', 'author'])
            ->active()
            ->byGenre($genre)
            ->orderBy('created_at', 'desc')
            ->paginate(12);

        return response()->json([
            'success' => true,
            'data' => $books,
            'genre' => $genre
        ]);
    }

    /**
     * Start book purchase (reader buys the listing). PayPal confirm unlocks order.
     */
    public function purchase(Request $request, $id): JsonResponse
    {
        if (!Schema::hasTable('book_advert_purchases')) {
            return response()->json([
                'success' => false,
                'message' => 'Run migrations: book_advert_purchases table missing.',
            ], 503);
        }

        $book = Book::active()->findOrFail($id);
        abort_if($book->soldByType() === 'advert', 422, 'This is an external book advert. Use its advertiser purchase link.');
        $customerId = Auth::id();

        if ((int) $book->user_id === (int) $customerId) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot purchase your own book listing.',
            ], 422);
        }

        $format = $request->input('format', $book->format);
        $price = (float) ($book->price ?? 0);
        $currency = strtoupper($book->currency ?: 'USD');

        $existing = BookAdvertPurchase::where('customer_id', $customerId)
            ->where('book_id', $book->id)
            ->where('payment_status', 'completed')
            ->latest('id')
            ->first();

        if ($existing) {
            return response()->json([
                'success' => true,
                'message' => 'Already purchased.',
                'data' => [
                    'purchase_id' => $existing->id,
                    'payment_status' => 'completed',
                    'amount' => (float) $existing->price_paid,
                    'currency' => $existing->currency,
                    'format' => $existing->format,
                    'fulfillment' => in_array($existing->format, ['ebook', 'audiobook'], true) ? 'digital' : 'seller',
                    'download_token' => $existing->isDownloadValid() ? $existing->download_token : null,
                    'download_url' => $existing->isDownloadValid()
                        ? url('/api/v1/books-adverts/purchases/download/'.$existing->download_token)
                        : null,
                    'seller_email' => $book->user?->email,
                ],
            ]);
        }

        // Free books — complete immediately
        if ($price <= 0) {
            $purchase = BookAdvertPurchase::create([
                'customer_id' => $customerId,
                'book_id' => $book->id,
                'seller_id' => $book->user_id,
                'book_slug' => $book->slug,
                'title' => $book->title,
                'format' => $format,
                'price_paid' => 0,
                'fee_percent' => 0,
                'platform_fee' => 0,
                'seller_amount' => 0,
                'currency' => $currency,
                'payment_status' => 'completed',
                'payment_method' => 'free',
            ]);
            $this->sendDownloadEmail($purchase, $book);

            return response()->json([
                'success' => true,
                'message' => 'Book claimed successfully.',
                'data' => [
                    'purchase_id' => $purchase->id,
                    'payment_status' => 'completed',
                    'amount' => 0,
                    'currency' => $currency,
                    'format' => $format,
                    'fulfillment' => in_array($format, ['ebook', 'audiobook'], true) ? 'digital' : 'seller',
                    'download_token' => $purchase->download_token,
                    'download_url' => url('/api/v1/books-adverts/purchases/download/'.$purchase->download_token),
                    'seller_email' => $book->user?->email,
                    'money_flow' => [
                        'buyer_pays' => 0,
                        'platform_fee' => 0,
                        'seller_receives' => 0,
                        'note' => 'Free listing — no payment.',
                    ],
                ],
            ]);
        }

        $fee = $book->feeSplit($price);

        $pending = BookAdvertPurchase::where('customer_id', $customerId)
            ->where('book_id', $book->id)
            ->where('payment_status', 'pending')
            ->latest('id')
            ->first();

        if (!$pending) {
            $pending = BookAdvertPurchase::create([
                'customer_id' => $customerId,
                'book_id' => $book->id,
                'seller_id' => $book->user_id,
                'book_slug' => $book->slug,
                'title' => $book->title,
                'format' => $format,
                'price_paid' => $price,
                'fee_percent' => $fee['fee_percent'],
                'platform_fee' => $fee['platform_fee'],
                'seller_amount' => $fee['seller_amount'],
                'currency' => $currency,
                'payment_status' => 'pending',
            ]);
        } else {
            $pending->update([
                'format' => $format,
                'price_paid' => $price,
                'seller_id' => $book->user_id,
                'fee_percent' => $fee['fee_percent'],
                'platform_fee' => $fee['platform_fee'],
                'seller_amount' => $fee['seller_amount'],
                'currency' => $currency,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Order created. Complete PayPal or crypto payment to finish your purchase.',
            'data' => [
                'purchase_id' => $pending->id,
                'payment_status' => 'pending',
                'amount' => (float) $pending->price_paid,
                'currency' => $pending->currency,
                'title' => $pending->title,
                'format' => $pending->format,
                'fulfillment' => in_array($pending->format, ['ebook', 'audiobook'], true) ? 'digital' : 'seller',
                'platform_fee' => (float) $pending->platform_fee,
                'seller_amount' => (float) $pending->seller_amount,
                'fee_percent' => (float) $pending->fee_percent,
                'money_flow' => [
                    'buyer_pays' => (float) $pending->price_paid,
                    'platform_fee' => (float) $pending->platform_fee,
                    'seller_receives' => (float) $pending->seller_amount,
                    'note' => $book->soldByType() === 'wwa'
                        ? 'You pay Worldwide Adverts, who sell this book directly.'
                        : sprintf(
                            'You pay WWA. %.0f%% goes to the seller; %.0f%% is the platform fee.',
                            100 - (float) $pending->fee_percent,
                            (float) $pending->fee_percent
                        ),
                ],
            ],
        ], 201);
    }

    /**
     * Confirm PayPal payment for a book purchase.
     */
    public function confirmPurchasePayment(Request $request, int $purchaseId): JsonResponse
    {
        if (!Schema::hasTable('book_advert_purchases')) {
            return response()->json(['success' => false, 'message' => 'Not available'], 503);
        }

        $purchase = BookAdvertPurchase::find($purchaseId);
        if (!$purchase || (int) $purchase->customer_id !== (int) Auth::id()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $book = Book::with('user')->find($purchase->book_id);

        if ($purchase->payment_status === 'completed') {
            return response()->json([
                'success' => true,
                'message' => 'Already paid.',
                'data' => [
                    'purchase_id' => $purchase->id,
                    'payment_status' => 'completed',
                    'format' => $purchase->format,
                    'fulfillment' => in_array($purchase->format, ['ebook', 'audiobook'], true) ? 'digital' : 'seller',
                    'download_token' => $purchase->isDownloadValid() ? $purchase->download_token : null,
                    'download_url' => $purchase->isDownloadValid()
                        ? url('/api/v1/books-adverts/purchases/download/'.$purchase->download_token)
                        : null,
                    'seller_email' => $book?->user?->email,
                    'seller_name' => $book?->author_name,
                ],
            ]);
        }

        $request->validate([
            'payment_id' => 'required|string|max:255',
            'payment_method' => 'nullable|string|max:50',
        ]);

        $verified = $this->verifyClientPaymentOrFail(
            $request,
            (float) $purchase->price_paid,
            'book_advert',
            $purchase->id
        );
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        $purchase->payment_id = $verified['payment_id'];
        $purchase->markCompleted($request->input('payment_method', 'paypal'));

        $gross = (float) $purchase->price_paid;
        $split = $book ? $book->feeSplit($gross) : PlatformFeeHelper::split($gross);
        $platformFee = (float) ($purchase->platform_fee ?? 0);
        $sellerAmount = (float) ($purchase->seller_amount ?? 0);
        if ($platformFee < 0.01 && $sellerAmount < 0.01 && $gross >= 0.01) {
            $platformFee = $split['platform_fee'];
            $sellerAmount = $split['seller_amount'];
        }
        $purchase->forceFill([
            'seller_id' => $purchase->seller_id ?: ($book?->user_id),
            'fee_percent' => $split['fee_percent'],
            'platform_fee' => $platformFee,
            'seller_amount' => $sellerAmount,
        ])->save();

        $sellerId = $purchase->seller_id
            ? (int) $purchase->seller_id
            : ($book?->user_id ? (int) $book->user_id : null);

        $this->recordMarketplaceSaleMoneyFlow(
            'book_advert',
            $gross,
            $platformFee,
            $sellerAmount,
            'book_advert_purchase',
            $purchase->id,
            $verified['payment_id'],
            Auth::id() ? (int) Auth::id() : null,
            $sellerId,
            $purchase->currency ?: 'USD',
            'Book purchase'
        );

        if ($book) {
            $this->sendDownloadEmail($purchase, $book);
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment complete. Your book order is confirmed.',
            'data' => [
                'purchase_id' => $purchase->id,
                'payment_status' => 'completed',
                'format' => $purchase->format,
                'fulfillment' => in_array($purchase->format, ['ebook', 'audiobook'], true) ? 'digital' : 'seller',
                'download_token' => $purchase->download_token,
                'download_url' => url('/api/v1/books-adverts/purchases/download/'.$purchase->download_token),
                'seller_email' => $book?->user?->email,
                'seller_name' => $book?->author_name,
                'amount' => (float) $purchase->price_paid,
                'currency' => $purchase->currency,
                'platform_fee' => $platformFee,
                'seller_amount' => $sellerAmount,
                'fee_percent' => (float) ($purchase->fee_percent ?? $split['fee_percent']),
                'money_flow' => [
                    'buyer_pays' => $gross,
                    'platform_fee' => $platformFee,
                    'seller_receives' => $sellerAmount,
                    'note' => 'Payment received by Worldwide Adverts. Seller share is credited to the seller for payout.',
                ],
            ],
        ]);
    }

    /**
     * Download digital book content after purchase (sample/ebook files).
     */
    public function downloadPurchase(string $token)
    {
        if (!Schema::hasTable('book_advert_purchases')) {
            abort(404);
        }

        $purchase = BookAdvertPurchase::where('download_token', $token)->first();
        if ($purchase && $purchase->payment_status === 'completed' && $purchase->downloadsLeft() === 0) {
            return response()->json([
                'success' => false,
                'message' => 'This download link has been used '.BookAdvertPurchase::downloadLimit().' times. Contact us with order '.$purchase->id.' if you need it again.',
            ], 403);
        }
        if (!$purchase || !$purchase->isDownloadValid()) {
            return response()->json(['success' => false, 'message' => 'Download unavailable or expired'], 403);
        }

        $book = Book::find($purchase->book_id);
        if (!$book) {
            return response()->json(['success' => false, 'message' => 'Book not found'], 404);
        }

        $purchase->increment('download_attempts');

        // EPUBs are stamped with the buyer's details on every download (Clive, Dec 2026)
        if (!empty($book->digital_file)
            && str_ends_with(strtolower($book->digital_file), '.epub')
            && Storage::disk('public')->exists($book->digital_file)) {
            try {
                $stamped = app(EpubStamper::class)->stamp(
                    Storage::disk('public')->path($book->digital_file),
                    $this->buyerStampDetails($purchase, $book)
                );

                return response()->download(
                    $stamped,
                    Str::slug($book->title ?: 'ebook').'.epub',
                    ['Content-Type' => 'application/epub+zip']
                )->deleteFileAfterSend(true);
            } catch (\Throwable $e) {
                report($e);
                $purchase->decrement('download_attempts');

                return response()->json(['success' => false, 'message' => 'The ebook could not be prepared. Please try again or contact us.'], 500);
            }
        }

        // Prefer full digital file, then sample attachments
        if (!empty($book->digital_file) && Storage::disk('public')->exists($book->digital_file)) {
            return Storage::disk('public')->download(
                $book->digital_file,
                basename($book->digital_file)
            );
        }

        $samples = is_array($book->sample_files) ? $book->sample_files : [];
        if (!empty($samples)) {
            $first = $samples[0];
            $path = is_array($first) ? ($first['path'] ?? null) : $first;
            if ($path && Storage::disk('public')->exists($path)) {
                $name = is_array($first) ? ($first['name'] ?? basename($path)) : basename($path);
                return Storage::disk('public')->download($path, $name);
            }
        }

        // Receipt / order confirmation when no digital file is attached
        $lines = [
            'World Wide Adverts — Book Order Receipt',
            '=======================================',
            'Order ID: '.$purchase->id,
            'Title: '.$book->title,
            'Author: '.$book->author_name,
            'Format: '.$purchase->format,
            'Paid: '.$purchase->currency.' '.$purchase->price_paid,
            'Status: '.$purchase->payment_status,
            'Purchased: '.$purchase->updated_at,
            '',
            in_array($purchase->format, ['ebook', 'audiobook'], true)
                ? 'Digital fulfillment: contact the seller if a file was not attached to this listing.'
                : 'Physical fulfillment: the seller will arrange shipping. Contact them with this order ID.',
            'Seller email: '.($book->user?->email ?? 'n/a'),
        ];

        return response($content = implode("\n", $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="book-order-'.$purchase->id.'.txt"',
        ]);
    }

    /**
     * Process payment for upsell tier.
     */
    public function processPayment(Request $request, Book $book): JsonResponse
    {
        if ($book->user_id !== $this->actorUsersUserId(false)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized'
            ], 403);
        }

        $request->validate([
            'payment_method' => 'required|string',
            'transaction_id' => 'required|string',
            'payment_id' => 'nullable|string',
            'payment_reference' => 'nullable|string',
        ]);

        try {
            $expected = (float) ($book->upsell_price
                ?? optional(AdPricingPlan::find($book->pricing_plan_id))->price
                ?? 0);
            if ($expected < 0.01) {
                return response()->json([
                    'success' => false,
                    'message' => 'Listing plan amount missing — cannot mark paid without a priced tier.',
                    'defence' => 'payment_verification',
                ], 422);
            }

            $verified = $this->verifyClientPaymentOrFail(
                $request,
                $expected,
                'book_listing',
                $book->id,
                'USD',
                'transaction_id'
            );
            if ($verified instanceof JsonResponse) {
                return $verified;
            }

            $book->update([
                'payment_status' => 'paid',
                'payment_transaction_id' => $verified['payment_id'],
                'paid_at' => now(),
                'expires_at' => now()->addDays(30) // 30 days visibility
            ]);

            // Listing / advert fee → 100% Worldwide Adverts (platform)
            $this->recordPlatformFeeMoneyFlow(
                'book_listing',
                $expected,
                'listing_fee',
                'book_listing',
                $book->id,
                $verified['payment_id'],
                Auth::id() ? (int) Auth::id() : null,
                'USD',
                'Book listing / promotion fee'
            );

            return response()->json([
                'success' => true,
                'message' => 'Payment processed successfully!',
                'data' => $book->fresh(),
                'money_flow' => [
                    'buyer_pays' => $expected,
                    'platform_fee' => $expected,
                    'seller_receives' => 0,
                    'note' => 'Listing fees are Worldwide Adverts revenue (not paid to the seller).',
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Payment processing failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get books statistics for admin dashboard.
     */
    public function getStatistics(): JsonResponse
    {
        $topGenre = Book::selectRaw('genre, COUNT(*) as count')
            ->whereNotNull('genre')
            ->groupBy('genre')
            ->orderByDesc('count')
            ->first();

        $stats = [
            'total_books' => Book::count(),
            'active_books' => Book::active()->count(),
            'pending_books' => Book::where('status', 'pending')->count(),
            'promoted_books' => Book::promoted()->active()->count(),
            'verified_authors' => Book::where('verified_author', true)->distinct()->count('author_name'),
            'total_authors' => Book::distinct('user_id')->count('user_id'),
            'total_views' => (int) Book::sum('views_count'),
            'total_saves' => (int) Book::sum('saves_count'),
            'total_genres' => Book::whereNotNull('genre')->distinct()->count('genre'),
            'average_rating' => round((float) Book::whereNotNull('rating')->avg('rating'), 1) ?: 0,
            'most_popular_genre' => $topGenre?->genre ?? '—',
            'featured_books_count' => Book::active()->promoted()->count(),
            'books_by_type' => Book::selectRaw('book_type, COUNT(*) as count')
                ->groupBy('book_type')
                ->pluck('count', 'book_type'),
            'books_by_genre' => Book::selectRaw('genre, COUNT(*) as count')
                ->whereNotNull('genre')
                ->groupBy('genre')
                ->pluck('count', 'genre'),
            'books_by_country' => Book::selectRaw('country, COUNT(*) as count')
                ->groupBy('country')
                ->pluck('count', 'country'),
            'recent_books' => Book::with(['user', 'author'])
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get(),
        ];

        return response()->json([
            'success' => true,
            'data' => $stats
        ]);
    }

    /**
     * Get trending genres
     */
    public function getTrendingGenres(): JsonResponse
    {
        $trendingGenres = Book::selectRaw('genre as name, COUNT(*) as count, SUM(views_count) as total_views')
            ->whereNotNull('genre')
            ->where('status', 'active')
            ->groupBy('genre')
            ->orderBy('total_views', 'desc')
            ->take(10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $trendingGenres
        ]);
    }

    /** Map JWT customer auth to users.user_id for books FK. */
    /** What the book page says about the download (format, how many times, how long). */
    private function downloadInfo(Book $book): ?array
    {
        if ($book->soldByType() === 'advert' || empty($book->digital_file)) {
            return null;
        }

        return [
            'format' => strtolower(pathinfo($book->digital_file, PATHINFO_EXTENSION)) ?: null,
            'limit' => BookAdvertPurchase::downloadLimit(),
            'days' => BookAdvertPurchase::downloadDays(),
            'emailed' => true,
            'stamped' => str_ends_with(strtolower($book->digital_file), '.epub'),
        ];
    }

    private function buyerStampDetails(BookAdvertPurchase $purchase, Book $book): array
    {
        $buyer = DB::table('customer')->where('customer_id', $purchase->customer_id)->first(['first_name', 'last_name', 'email']);

        return [
            'name' => trim(($buyer->first_name ?? '').' '.($buyer->last_name ?? '')),
            'email' => $buyer->email ?? '',
            'order' => 'WWA-'.$purchase->id,
            'date' => optional($purchase->updated_at)->format('j F Y') ?? date('j F Y'),
            'seller' => $book->sellerInfo()['name'] ?? 'Worldwide Adverts',
        ];
    }

    /** Emails the buyer their download link; never blocks the purchase. */
    private function sendDownloadEmail(BookAdvertPurchase $purchase, Book $book): void
    {
        if (empty($book->digital_file) || !$purchase->download_token) {
            return;
        }
        try {
            $details = $this->buyerStampDetails($purchase, $book);
            if (!$details['email']) {
                return;
            }
            Mail::to($details['email'], $details['name'] ?: null)->send(new BookDownloadMail(
                buyerName: $details['name'],
                bookTitle: (string) $book->title,
                sellerName: $details['seller'],
                downloadUrl: url('/api/v1/books-adverts/purchases/download/'.$purchase->download_token),
                downloadLimit: BookAdvertPurchase::downloadLimit(),
                expiresOn: optional($purchase->download_token_expires_at)->format('j F Y'),
                orderNumber: $details['order'],
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function actorUsersUserId(bool $createIfMissing = true): ?int
    {
        return CommunityAuthHelper::usersUserId(null, $createIfMissing);
    }

    /** Keep only columns that exist on the `books` table */
    private static function filterBookTableAttributes(array $data): array
    {
        $deny = [
            'is_promoted', 'is_featured', 'is_sponsored', 'is_top_category',
            'upsell_tier', 'upsell_price', 'pricing_plan_id', 'payment_status',
            'subtitle', 'author_bio', 'author_photo', 'author_photo_url',
            'author_social_links', 'location_address', 'latitude', 'longitude',
            'cover_image_url', 'agreed_to_terms', 'verified_author_badge',
            'upsell_type',
        ];

        foreach ($deny as $key) {
            unset($data[$key]);
        }

        $allowed = [];
        foreach ($data as $key => $value) {
            if (Schema::hasColumn('books', $key)) {
                $allowed[$key] = $value;
            }
        }

        return $allowed;
    }
}
