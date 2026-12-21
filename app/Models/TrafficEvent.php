<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrafficEvent extends Model
{
    protected $table = 'traffic_events';

    /** Only created_at is stored; events are immutable. */
    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'session_id',
        'platform',
        'visitor_hash',
        'path',
        'category',
        'referrer_host',
        'device_type',
        'browser',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function scopeBetween($query, $from, $to)
    {
        return $query->whereBetween('created_at', [$from, $to]);
    }
}
