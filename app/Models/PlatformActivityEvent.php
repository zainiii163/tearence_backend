<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformActivityEvent extends Model
{
    protected $table = 'platform_activity_events';

    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'login_log_id',
        'event_type',
        'category',
        'actor_type',
        'actor_id',
        'actor_email',
        'platform',
        'source',
        'ip_hash',
        'country',
        'city',
        'device_type',
        'browser',
        'http_method',
        'http_status',
        'correlation_id',
        'error_code',
        'error_summary',
        'metadata',
        'created_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'http_status' => 'integer',
        'actor_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function scopeBetween($query, $from, $to)
    {
        return $query->whereBetween('created_at', [$from, $to]);
    }
}
