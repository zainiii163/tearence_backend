<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TravelBooking extends Model
{
    protected $table = 'travel_bookings';

    protected $guarded = [];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'price_per_unit' => 'decimal:2',
        'total_price' => 'decimal:2',
        'guests' => 'integer',
        'quantity' => 'integer',
        'adults' => 'integer',
        'children' => 'integer',
        'nights' => 'integer',
        'responded_at' => 'datetime',
    ];

    /** Statuses a booking can move to, and who may set them. */
    public const OWNER_STATUSES = ['confirmed', 'declined', 'completed', 'cancelled'];

    /** Bookings that take a room or place on their dates (requests don't, until confirmed). */
    public const HOLDING_STATUSES = ['confirmed'];

    /** Bookings that count as money in for the business. */
    public const EARNING_STATUSES = ['confirmed', 'completed'];

    public function advert(): BelongsTo
    {
        return $this->belongsTo(ResortsTravel::class, 'advert_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'user_id');
    }
}
