<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A promoter's membership of the WWA affiliate programme (joined from the dashboard, approved by WWA).
 */
class AffiliateMembership extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = [
        'customer_id',
        'status',
        'social_media_links',
        'audience_description',
        'promotion_methods',
        'website_url',
        'estimated_monthly_audience',
        'country',
        'rejection_reason',
        'reviewed_by',
        'reviewed_at',
        'submitted_at',
    ];

    protected $casts = [
        'social_media_links' => 'array',
        'promotion_methods' => 'array',
        'reviewed_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'customer_id');
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public static function approvedFor(?int $customerId): bool
    {
        return $customerId
            && static::where('customer_id', $customerId)->where('status', self::STATUS_APPROVED)->exists();
    }
}
