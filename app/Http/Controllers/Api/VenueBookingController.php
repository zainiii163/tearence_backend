<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerNotification;
use App\Models\EventsVenuesAdvert;
use App\Models\VenueBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Venue booking requests: a guest asks for a date, the venue owner confirms or declines.
 * Payment and final details are arranged between them.
 */
class VenueBookingController extends Controller
{
    public function store(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'contact_name' => 'required|string|max:255',
            'contact_email' => 'required|email|max:255',
            'contact_phone' => 'required|string|max:40',
            'event_type' => 'nullable|string|max:100',
            'event_date' => 'required|date|after_or_equal:today',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            'guests' => 'required|integer|min:1|max:100000',
            'message' => 'nullable|string|max:2000',
        ]);

        $venue = EventsVenuesAdvert::where('advert_type', 'venue')->findOrFail($id);
        if ((int) $venue->user_id === (int) Auth::id()) {
            return response()->json(['success' => false, 'message' => 'You cannot book your own venue.'], 422);
        }
        if ($venue->capacity && (int) $data['guests'] > (int) $venue->capacity) {
            return response()->json([
                'success' => false,
                'message' => "This venue holds up to {$venue->capacity} guests.",
            ], 422);
        }

        $clash = VenueBooking::query()
            ->where('venue_id', $venue->id)
            ->where('status', 'confirmed')
            ->whereDate('event_date', $data['event_date'])
            ->exists();
        if ($clash) {
            return response()->json(['success' => false, 'message' => 'This venue is already booked on that date.'], 422);
        }

        $booking = VenueBooking::create($data + [
            'venue_id' => $venue->id,
            'user_id' => Auth::id(),
            'status' => 'pending',
        ]);

        $this->notify((int) $venue->user_id, 'New venue booking request', sprintf(
            '%s asked to book "%s" on %s for %d guests.',
            $booking->contact_name,
            $venue->title,
            $booking->event_date->format('j M Y'),
            $booking->guests
        ), $booking, '/dashboard?tab=events-venues&sub=bookings');

        return response()->json([
            'success' => true,
            'message' => 'Booking request sent. The venue will confirm or decline it.',
            'data' => $booking->load('venue:id,title,slug,city,country'),
        ], 201);
    }

    /** Bookings the signed-in customer asked for. */
    public function mine(): JsonResponse
    {
        $rows = VenueBooking::with('venue:id,title,slug,city,country')
            ->where('user_id', Auth::id())
            ->latest('event_date')
            ->limit(100)
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** The venue owner's booking inbox across all their venues. */
    public function received(Request $request): JsonResponse
    {
        $ownerId = (int) Auth::id();
        $base = VenueBooking::query()->whereHas('venue', fn ($q) => $q->where('user_id', $ownerId));

        $rows = (clone $base)
            ->with('venue:id,title,slug,city,country')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByRaw("FIELD(status, 'pending', 'confirmed', 'completed', 'declined', 'cancelled')")
            ->orderBy('event_date')
            ->limit(200)
            ->get();

        $counts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'success' => true,
            'data' => $rows,
            'summary' => [
                'pending' => (int) ($counts['pending'] ?? 0),
                'confirmed' => (int) ($counts['confirmed'] ?? 0),
                'completed' => (int) ($counts['completed'] ?? 0),
            ],
        ]);
    }

    /** Owner confirms / declines / completes / cancels; the guest may cancel their own booking. */
    public function updateStatus(Request $request, $bookingId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(VenueBooking::OWNER_STATUSES)],
            'owner_note' => 'nullable|string|max:1000',
        ]);

        $booking = VenueBooking::with('venue')->findOrFail($bookingId);
        $userId = (int) Auth::id();
        $isOwner = (int) $booking->venue?->user_id === $userId;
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
            $clash = VenueBooking::query()
                ->where('venue_id', $booking->venue_id)
                ->where('status', 'confirmed')
                ->whereDate('event_date', $booking->event_date->toDateString())
                ->where('id', '!=', $booking->id)
                ->exists();
            if ($clash) {
                return response()->json(['success' => false, 'message' => 'Cannot confirm: another booking is already confirmed for that date.'], 422);
            }
        }

        $booking->update([
            'status' => $data['status'],
            'owner_note' => $isOwner ? ($data['owner_note'] ?? $booking->owner_note) : $booking->owner_note,
            'responded_at' => $isOwner ? now() : $booking->responded_at,
        ]);

        if ($isOwner && $booking->user_id && in_array($data['status'], ['confirmed', 'declined', 'cancelled'], true)) {
            $this->notify((int) $booking->user_id, 'Venue booking '.$data['status'], sprintf(
                'Your request for "%s" on %s was %s.%s',
                $booking->venue?->title ?? 'the venue',
                $booking->event_date->format('j M Y'),
                $data['status'],
                $booking->owner_note ? ' Note: '.$booking->owner_note : ''
            ), $booking, '/dashboard?tab=overview');
        }

        return response()->json(['success' => true, 'data' => $booking->fresh('venue:id,title,slug,city,country')]);
    }

    private function notify(int $customerId, string $title, string $message, VenueBooking $booking, string $url): void
    {
        if ($customerId <= 0) {
            return;
        }

        try {
            CustomerNotification::notify($customerId, CustomerNotification::TYPE_SALE, $message, $title, [
                'hub' => 'events-venues',
                'booking_id' => $booking->id,
                'listing_id' => (string) $booking->venue_id,
                'url' => $url,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
