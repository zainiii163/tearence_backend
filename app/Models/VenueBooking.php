<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VenueBooking extends Model
{
    protected $table = 'venue_bookings';

    protected $guarded = [];

    protected $casts = [
        'event_date' => 'date',
        'guests' => 'integer',
        'responded_at' => 'datetime',
    ];

    /** Statuses the venue owner can move a booking to. */
    public const OWNER_STATUSES = ['confirmed', 'declined', 'completed', 'cancelled'];

    public function venue(): BelongsTo
    {
        // venue_id holds the id of the venue listing in events_venues_adverts
        return $this->belongsTo(EventsVenuesAdvert::class, 'venue_id');
    }
}
