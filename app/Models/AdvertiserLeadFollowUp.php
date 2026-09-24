<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvertiserLeadFollowUp extends Model
{
    public const TYPE_DAY0 = 'day0_recap';
    public const TYPE_DAY2 = 'day2_faq';
    public const TYPE_DAY5 = 'day5_promo';

    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'advertiser_lead_id',
        'type',
        'status',
        'scheduled_at',
        'sent_at',
        'subject',
        'payload',
        'error',
    ];

    protected $casts = [
        'payload' => 'array',
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(AdvertiserLead::class, 'advertiser_lead_id');
    }
}
