<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassifiedAd extends Model
{
    public const CATEGORIES = [
        'for_sale' => 'For sale',
        'wanted' => 'Wanted',
        'services' => 'Services',
        'jobs' => 'Jobs',
        'property' => 'Property',
        'notices' => 'Notices',
        'other' => 'Other',
    ];

    public const FREE_DAYS = 3;
    public const MAX_BODY = 600;
    public const MAX_IMAGES = 3;

    protected $guarded = [];

    protected $casts = [
        'images' => 'array',
        'expires_at' => 'datetime',
    ];

    public function scopeLive($query)
    {
        return $query->where('status', 'active')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
