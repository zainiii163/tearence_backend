<?php

namespace App\Models;

use App\Helpers\MediaUrlHelper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A visa or scholarship opportunity. Members' posts stay pending until a WWA admin approves them.
 */
class VisaScholarship extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const KINDS = ['visa' => 'Visa', 'scholarship' => 'Scholarship'];

    protected $fillable = [
        'customer_id',
        'kind',
        'title',
        'country',
        'provider',
        'description',
        'link_url',
        'deadline',
        'image',
        'status',
        'rejection_reason',
        'posted_by_admin',
        'reviewed_by',
        'reviewed_at',
        'views_count',
    ];

    protected $casts = [
        'deadline' => 'date',
        'posted_by_admin' => 'boolean',
        'reviewed_at' => 'datetime',
    ];

    protected $appends = ['image_url'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'customer_id');
    }

    /** Stray spaces split one country into several filters (" Iceland" vs "Iceland"). */
    public function setCountryAttribute($value): void
    {
        $this->attributes['country'] = is_string($value) ? trim(preg_replace('/\s+/', ' ', $value)) : $value;
    }

    public function setProviderAttribute($value): void
    {
        $this->attributes['provider'] = is_string($value) ? trim($value) : $value;
    }

    public function getImageUrlAttribute(): ?string
    {
        return MediaUrlHelper::resolve($this->image);
    }

    public function scopeApproved($query)
    {
        // Stays up while valid: hidden once its deadline has passed
        return $query->where('status', self::STATUS_APPROVED)
            ->where(fn ($q) => $q->whereNull('deadline')->orWhere('deadline', '>=', now()->toDateString()));
    }
}
