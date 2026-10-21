<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\ResortsTravel;
use App\Models\TravelBooking;
use App\Services\TravelPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Resorts & travel bookings: price quotes, booking requests, the business's booking inbox
 * and the price options a business sets on its listings.
 *
 * Bookings are requests: the guest asks, the business confirms or declines, payment is arranged between them.
 */
class TravelBookingController extends Controller
{
    public function __construct(private TravelPricingService $pricing) {}

    /** Public: price options for a listing. */
    public function prices($id): JsonResponse
    {
        $advert = ResortsTravel::findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => [
                'currency' => $advert->currency ?: 'GBP',
                'options' => $this->pricing->options($advert),
                'units' => TravelPricingService::UNITS,
            ],
        ]);
    }

    /** Public: total price and availability for dates / party size, before booking. */
    public function quote(Request $request, $id): JsonResponse
    {
        $data = $request->validate($this->quoteRules());
        $advert = ResortsTravel::findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->pricing->quote($advert, $data)]);
    }

    public function store(Request $request, $id): JsonResponse
    {
        $data = $request->validate($this->quoteRules() + [
            'guest_name' => 'required|string|max:255',
            'guest_email' => 'required|email',
            'guest_phone' => 'required|string|max:40',
            'special_requests' => 'nullable|string|max:2000',
        ]);

        $advert = ResortsTravel::findOrFail($id);
        if ((int) $advert->user_id === (int) Auth::id()) {
            return response()->json(['success' => false, 'message' => 'You cannot book your own listing.'], 422);
        }

        $quote = $this->pricing->quote($advert, $data);
        if (! $quote['available']) {
            return response()->json(['success' => false, 'message' => $quote['message'] ?: 'Not available for these dates.', 'data' => $quote], 422);
        }

        $booking = TravelBooking::create([
            'advert_id' => $advert->id,
            'user_id' => Auth::id(),
            'start_date' => $quote['start_date'],
            'end_date' => $quote['end_date'],
            'guests' => $quote['guests'],
            'guest_name' => $data['guest_name'],
            'guest_email' => $data['guest_email'],
            'guest_phone' => $data['guest_phone'],
            'special_requests' => $data['special_requests'] ?? null,
            'option_key' => $quote['option']['key'],
            'option_label' => $quote['option']['label'],
            'price_unit' => $quote['option']['unit'],
            'quantity' => $quote['quantity'],
            'adults' => $quote['adults'],
            'children' => $quote['children'],
            'nights' => $quote['nights'],
            'price_per_unit' => $quote['unit_price'],
            'total_price' => $quote['total_price'],
            'currency' => $quote['currency'],
            'status' => 'pending',
        ]);

        $this->notify((int) $advert->user_id, 'New booking request', sprintf(
            '%s requested %s at "%s" for %s (%s %s).',
            $booking->guest_name,
            $booking->option_label,
            $advert->title,
            $this->dateRange($booking),
            $booking->currency,
            number_format((float) $booking->total_price, 2)
        ), $booking, '/dashboard?tab=resorts-travel&sub=bookings');

        $booking->load('advert:id,title,slug,city,country,main_image,advert_type');

        return response()->json([
            'success' => true,
            'message' => 'Booking request sent. The provider will confirm or decline it.',
            'data' => $booking,
        ], 201);
    }

    /** The business's booking inbox across all of its travel listings. */
    public function received(Request $request): JsonResponse
    {
        $ownerId = (int) Auth::id();
        $base = TravelBooking::query()->whereHas('advert', fn ($q) => $q->where('user_id', $ownerId));

        $query = (clone $base)
            ->with('advert:id,title,slug,advert_type,accommodation_type,experience_type,transport_type,currency')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('advert_id'), fn ($q) => $q->where('advert_id', $request->input('advert_id')))
            ->when($request->boolean('upcoming'), fn ($q) => $q->whereDate('end_date', '>=', now()->toDateString()))
            ->orderByRaw("FIELD(status, 'pending', 'confirmed', 'completed', 'declined', 'cancelled')")
            ->orderBy('start_date');

        $perPage = max(1, min((int) $request->input('per_page', 50), 100));
        $page = $query->paginate($perPage);

        $counts = (clone $base)->selectRaw('status, COUNT(*) as total, SUM(total_price) as value')->groupBy('status')->get()->keyBy('status');

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'summary' => [
                'pending' => (int) ($counts['pending']->total ?? 0),
                'confirmed' => (int) ($counts['confirmed']->total ?? 0),
                'completed' => (int) ($counts['completed']->total ?? 0),
                'pending_value' => round((float) ($counts['pending']->value ?? 0), 2),
                'confirmed_value' => round((float) ($counts['confirmed']->value ?? 0) + (float) ($counts['completed']->value ?? 0), 2),
                'upcoming' => (clone $base)->where('status', 'confirmed')->whereDate('start_date', '>=', now()->toDateString())->count(),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Owner confirms / declines / completes / cancels; a guest may cancel their own upcoming booking. */
    public function updateStatus(Request $request, $bookingId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(TravelBooking::OWNER_STATUSES)],
            'owner_note' => 'nullable|string|max:1000',
        ]);

        $booking = TravelBooking::with('advert')->findOrFail($bookingId);
        $userId = (int) Auth::id();
        $isOwner = (int) $booking->advert?->user_id === $userId;
        $isGuest = (int) $booking->user_id === $userId;

        if (! $isOwner && ! ($isGuest && $data['status'] === 'cancelled')) {
            return response()->json(['success' => false, 'message' => 'You cannot change this booking.'], 403);
        }

        $allowed = [
            'pending' => ['confirmed', 'declined', 'cancelled'],
            'confirmed' => ['completed', 'cancelled'],
        ];
        if (! in_array($data['status'], $allowed[$booking->status] ?? [], true)) {
            return response()->json(['success' => false, 'message' => "A {$booking->status} booking cannot be marked {$data['status']}."], 422);
        }

        if ($data['status'] === 'confirmed') {
            $quote = $this->pricing->quote($booking->advert, [
                'option_key' => $booking->option_key ?: null,
                'start_date' => max($booking->start_date->toDateString(), now()->toDateString()),
                'end_date' => $booking->end_date?->toDateString(),
                'quantity' => $booking->quantity,
                'adults' => $booking->adults ?? $booking->guests,
                'children' => $booking->children,
            ], $booking->id);
            if (! $quote['available']) {
                return response()->json(['success' => false, 'message' => 'Cannot confirm: '.($quote['message'] ?: 'no space left for these dates.')], 422);
            }
        }

        $booking->update([
            'status' => $data['status'],
            'owner_note' => $isOwner ? ($data['owner_note'] ?? $booking->owner_note) : $booking->owner_note,
            'responded_at' => $isOwner ? now() : $booking->responded_at,
        ]);

        $title = $booking->advert?->title ?? 'your booking';
        if ($isOwner && $booking->user_id && in_array($data['status'], ['confirmed', 'declined', 'cancelled'], true)) {
            $this->notify((int) $booking->user_id, 'Booking '.$data['status'], sprintf(
                'Your booking at "%s" for %s was %s.%s',
                $title,
                $this->dateRange($booking),
                $data['status'],
                ! empty($data['owner_note']) ? ' Message: '.$data['owner_note'] : ''
            ), $booking, $this->guestBookingsUrl((int) $booking->user_id));
        } elseif ($isGuest && ! $isOwner) {
            $this->notify((int) $booking->advert->user_id, 'Booking cancelled', sprintf(
                '%s cancelled their booking at "%s" for %s.',
                $booking->guest_name,
                $title,
                $this->dateRange($booking)
            ), $booking, '/dashboard?tab=resorts-travel&sub=bookings');
        }

        return response()->json(['success' => true, 'data' => $booking->fresh('advert:id,title,slug')]);
    }

    /** Owner sets the price options on one of its listings. */
    public function updatePrices(Request $request, $id): JsonResponse
    {
        $advert = ResortsTravel::findOrFail($id);
        if ((int) $advert->user_id !== (int) Auth::id()) {
            return response()->json(['success' => false, 'message' => 'You can only set prices on your own listings.'], 403);
        }

        $data = $request->validate([
            'currency' => 'nullable|string|size:3',
            'price_options' => 'present|array|max:20',
            'price_options.*.key' => 'nullable|string|max:64',
            'price_options.*.label' => 'required|string|max:80',
            'price_options.*.unit' => ['required', Rule::in(array_keys(TravelPricingService::UNITS))],
            'price_options.*.price' => 'required|numeric|min:0|max:1000000',
            'price_options.*.child_price' => 'nullable|numeric|min:0|max:1000000',
            'price_options.*.capacity' => 'nullable|integer|min:1|max:1000',
            'price_options.*.available' => 'nullable|integer|min:0|max:10000',
            'price_options.*.min_nights' => 'nullable|integer|min:1|max:365',
            'price_options.*.description' => 'nullable|string|max:255',
        ]);

        $options = $this->pricing->normaliseOptions($data['price_options'], $advert->price_options ?? []);

        $advert->fill(['price_options' => $options] + $this->pricing->headlinePrices($options));
        if (! empty($data['currency'])) {
            $advert->currency = strtoupper($data['currency']);
        }
        $advert->save();

        return response()->json([
            'success' => true,
            'message' => 'Prices saved.',
            'data' => [
                'id' => $advert->id,
                'currency' => $advert->currency,
                'options' => $this->pricing->options($advert),
                'price_per_night' => $advert->price_per_night,
                'price_per_trip' => $advert->price_per_trip,
                'price_per_service' => $advert->price_per_service,
            ],
        ]);
    }

    private function quoteRules(): array
    {
        return [
            'option_key' => 'nullable|string|max:64',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date',
            'quantity' => 'nullable|integer|min:1|max:100',
            'adults' => 'nullable|integer|min:1|max:500',
            'children' => 'nullable|integer|min:0|max:500',
            'guests' => 'nullable|integer|min:1|max:500',
        ];
    }

    /** Business accounts see purchases under Sales & Purchases, personal accounts under My Purchases. */
    private function guestBookingsUrl(int $customerId): string
    {
        return Customer::where('customer_id', $customerId)->value('user_type') === 'business'
            ? '/dashboard?tab=commerce&sub=purchases'
            : '/dashboard?tab=purchases';
    }

    private function dateRange(TravelBooking $booking): string
    {
        $start = $booking->start_date?->format('j M Y');
        $end = $booking->end_date?->format('j M Y');

        return $end && $end !== $start ? "{$start} to {$end}" : (string) $start;
    }

    private function notify(int $customerId, string $title, string $message, TravelBooking $booking, string $url): void
    {
        if ($customerId <= 0) {
            return;
        }

        try {
            CustomerNotification::notify($customerId, CustomerNotification::TYPE_SALE, $message, $title, [
                'hub' => 'resorts-travel',
                'booking_id' => $booking->id,
                'listing_id' => (string) $booking->advert_id,
                'url' => $url,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
