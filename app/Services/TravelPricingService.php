<?php

namespace App\Services;

use App\Models\ResortsTravel;
use App\Models\TravelBooking;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prices and availability for resorts & travel bookings.
 *
 * A listing's price_options are set by the business, e.g.
 *   B&B:  {label: "Double room", unit: per_night, price: 85, capacity: 2, available: 3}
 *   Tour: {label: "Walking tour", unit: per_person, price: 45, child_price: 25, available: 12}
 * Listings without options fall back to price_per_night / price_per_trip / price_per_service.
 */
class TravelPricingService
{
    public const UNITS = [
        'per_night' => 'per night',
        'per_person' => 'per person',
        'per_group' => 'per group',
        'per_trip' => 'per trip',
    ];

    /** Options a listing offers, with the legacy single price turned into one option when none are set. */
    public function options(ResortsTravel $advert): array
    {
        $defaults = ['unit' => 'per_group', 'child_price' => null, 'capacity' => null, 'available' => null, 'min_nights' => null, 'description' => null];
        $options = collect($advert->price_options ?? [])
            ->filter(fn ($o) => is_array($o) && isset($o['key'], $o['label'], $o['price']))
            ->map(fn (array $o) => array_merge($defaults, $o))
            ->values()
            ->all();

        if ($options !== []) {
            return $options;
        }

        $legacy = match (true) {
            $advert->price_per_night !== null => ['per_night', $advert->price_per_night, $advert->guest_capacity],
            $advert->price_per_trip !== null => ['per_trip', $advert->price_per_trip, $advert->passenger_capacity],
            $advert->price_per_service !== null => ['per_group', $advert->price_per_service, $advert->group_size],
            default => null,
        };

        if (! $legacy) {
            return [];
        }

        return [[
            'key' => 'standard',
            'label' => 'Standard',
            'unit' => $legacy[0],
            'price' => (float) $legacy[1],
            'child_price' => null,
            'capacity' => $legacy[2] ? (int) $legacy[2] : null,
            'available' => null,
            'min_nights' => null,
        ]];
    }

    /**
     * Cleans the options a business submits and gives each a stable key.
     *
     * @param  array<int, array>  $input
     */
    public function normaliseOptions(array $input, array $existing = []): array
    {
        $used = [];
        $existingKeys = collect($existing)->pluck('key')->filter()->all();

        return collect($input)->map(function (array $o) use (&$used, $existingKeys) {
            $key = isset($o['key']) && in_array($o['key'], $existingKeys, true) ? $o['key'] : null;
            if (! $key) {
                $base = Str::slug($o['label']) ?: 'option';
                $key = $base;
                for ($i = 2; in_array($key, $used, true) || in_array($key, $existingKeys, true); $i++) {
                    $key = $base.'-'.$i;
                }
            }
            $used[] = $key;
            $unit = $o['unit'];

            return [
                'key' => $key,
                'label' => trim($o['label']),
                'unit' => $unit,
                'price' => round((float) $o['price'], 2),
                'child_price' => $unit === 'per_person' && isset($o['child_price']) && $o['child_price'] !== ''
                    ? round((float) $o['child_price'], 2) : null,
                'capacity' => isset($o['capacity']) && $o['capacity'] !== '' ? (int) $o['capacity'] : null,
                'available' => isset($o['available']) && $o['available'] !== '' ? (int) $o['available'] : null,
                'min_nights' => $unit === 'per_night' && ! empty($o['min_nights']) ? (int) $o['min_nights'] : null,
                'description' => isset($o['description']) ? (trim((string) $o['description']) ?: null) : null,
            ];
        })->values()->all();
    }

    /** Keeps the listing's headline "from" price in line with its cheapest option, so cards and price filters stay right. */
    public function headlinePrices(array $options): array
    {
        $from = fn (array $units) => collect($options)->whereIn('unit', $units)->min('price');

        return array_filter([
            'price_per_night' => $from(['per_night']),
            'price_per_trip' => $from(['per_trip']),
            'price_per_service' => $from(['per_person', 'per_group']),
        ], fn ($v) => $v !== null);
    }

    /**
     * Works out the price and checks availability for a booking request.
     *
     * @param  array{option_key?: ?string, start_date: string, end_date?: ?string, quantity?: ?int, adults?: ?int, children?: ?int, guests?: ?int}  $input
     *
     * @throws ValidationException when the request cannot be priced (unknown option, bad dates, too many guests)
     */
    public function quote(ResortsTravel $advert, array $input, ?int $ignoreBookingId = null): array
    {
        $options = $this->options($advert);
        if ($options === []) {
            throw ValidationException::withMessages(['option_key' => 'This listing has no prices set yet. Contact the provider.']);
        }

        $option = empty($input['option_key'])
            ? $options[0]
            : collect($options)->firstWhere('key', $input['option_key']);
        if (! $option) {
            throw ValidationException::withMessages(['option_key' => 'That price option is no longer offered. Pick another.']);
        }
        $unit = $option['unit'];

        $start = Carbon::parse($input['start_date'])->startOfDay();
        $end = ! empty($input['end_date']) ? Carbon::parse($input['end_date'])->startOfDay() : $start->copy();
        if ($start->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['start_date' => 'Choose a date from today onwards.']);
        }

        $nights = null;
        if ($unit === 'per_night') {
            if ($end->lte($start)) {
                throw ValidationException::withMessages(['end_date' => 'Check-out must be after check-in.']);
            }
            $nights = (int) $start->diffInDays($end);
            if (! empty($option['min_nights']) && $nights < $option['min_nights']) {
                throw ValidationException::withMessages(['end_date' => "Minimum stay is {$option['min_nights']} nights."]);
            }
        } elseif ($end->lt($start)) {
            $end = $start->copy();
        }

        $adults = max(1, (int) ($input['adults'] ?? $input['guests'] ?? 1));
        $children = max(0, (int) ($input['children'] ?? 0));
        $guests = $adults + $children;
        $quantity = $unit === 'per_person' ? $guests : max(1, (int) ($input['quantity'] ?? 1));

        if (! empty($option['capacity']) && $unit !== 'per_person' && $guests > $option['capacity'] * $quantity) {
            $what = $unit === 'per_night' ? 'rooms' : ($unit === 'per_trip' ? 'trips' : 'groups');
            throw ValidationException::withMessages(['guests' => "{$option['label']} takes up to {$option['capacity']} guests each. Add more {$what} or reduce guests."]);
        }

        $price = (float) $option['price'];
        $childPrice = $option['child_price'] !== null ? (float) $option['child_price'] : $price;
        $total = match ($unit) {
            'per_night' => $price * $nights * $quantity,
            'per_person' => $price * $adults + $childPrice * $children,
            default => $price * $quantity,
        };

        [$available, $remaining, $reason] = $this->availability($advert, $option, $start, $end, $quantity, $ignoreBookingId);

        return [
            'option' => ['key' => $option['key'], 'label' => $option['label'], 'unit' => $unit, 'unit_label' => self::UNITS[$unit] ?? $unit],
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'nights' => $nights,
            'quantity' => $quantity,
            'adults' => $adults,
            'children' => $children,
            'guests' => $guests,
            'unit_price' => round($price, 2),
            'child_price' => $unit === 'per_person' ? round($childPrice, 2) : null,
            'total_price' => round($total, 2),
            'currency' => $advert->currency ?: 'GBP',
            'available' => $available,
            'remaining' => $remaining,
            'message' => $reason,
        ];
    }

    /**
     * Rooms / places left for the dates, counting confirmed bookings only.
     *
     * @return array{0: bool, 1: ?int, 2: ?string}
     */
    private function availability(ResortsTravel $advert, array $option, Carbon $start, Carbon $end, int $requested, ?int $ignoreBookingId): array
    {
        if ($advert->availability_start && $start->lt(Carbon::parse($advert->availability_start)->startOfDay())) {
            return [false, null, 'Bookings open from '.Carbon::parse($advert->availability_start)->format('j M Y').'.'];
        }
        if ($advert->availability_end && $end->gt(Carbon::parse($advert->availability_end)->endOfDay())) {
            return [false, null, 'Not available after '.Carbon::parse($advert->availability_end)->format('j M Y').'.'];
        }

        if (empty($option['available'])) {
            return [true, null, null];
        }

        $taken = TravelBooking::query()
            ->where('advert_id', $advert->id)
            ->whereIn('status', TravelBooking::HOLDING_STATUSES)
            ->where(function ($q) use ($option) {
                $q->where('option_key', $option['key']);
                if ($option['key'] === 'standard') {
                    $q->orWhereNull('option_key');
                }
            })
            ->when($ignoreBookingId, fn ($q) => $q->where('id', '!=', $ignoreBookingId))
            ->when(
                $option['unit'] === 'per_night',
                fn ($q) => $q->whereDate('start_date', '<', $end)->whereDate('end_date', '>', $start),
                fn ($q) => $q->whereDate('start_date', $start)
            )
            ->sum($option['unit'] === 'per_person' ? 'guests' : 'quantity');

        $remaining = max(0, (int) $option['available'] - (int) $taken);
        if ($requested > $remaining) {
            $noun = match ($option['unit']) {
                'per_night' => 'room',
                'per_person' => 'place',
                default => 'booking',
            };

            return [false, $remaining, $remaining === 0
                ? 'Fully booked for these dates.'
                : "Only {$remaining} {$noun}".($remaining === 1 ? '' : 's').' left for these dates.'];
        }

        return [true, $remaining, null];
    }
}
