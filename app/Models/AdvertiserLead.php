<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AdvertiserLead extends Model
{
    public const STAGE_NEW = 'new';
    public const STAGE_QUALIFYING = 'qualifying';
    public const STAGE_QUALIFIED = 'qualified';
    public const STAGE_NURTURING = 'nurturing';
    public const STAGE_CONVERTED = 'converted';
    public const STAGE_LOST = 'lost';

    public const INTENT_COLD = 'cold';
    public const INTENT_WARM = 'warm';
    public const INTENT_HOT = 'hot';

    protected $fillable = [
        'name',
        'email',
        'phone',
        'business_name',
        'industry',
        'target_audience',
        'location',
        'budget_band',
        'goals',
        'timeline',
        'lead_score',
        'intent_band',
        'stage',
        'recommended_packages',
        'ai_summary',
        'next_action',
        'assigned_admin_id',
        'marketing_consent',
        'unsubscribed',
        'email_captured_at',
        'converted_at',
        'utm',
        'source_page',
        'ip_hash',
    ];

    protected $casts = [
        'recommended_packages' => 'array',
        'utm' => 'array',
        'marketing_consent' => 'boolean',
        'unsubscribed' => 'boolean',
        'lead_score' => 'integer',
        'email_captured_at' => 'datetime',
        'converted_at' => 'datetime',
    ];

    public function conversations(): HasMany
    {
        return $this->hasMany(AdvertiserLeadConversation::class);
    }

    public function latestConversation(): HasOne
    {
        return $this->hasOne(AdvertiserLeadConversation::class)->latestOfMany();
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(AdvertiserLeadFollowUp::class);
    }

    public static function intentBandFromScore(int $score): string
    {
        if ($score >= 70) {
            return self::INTENT_HOT;
        }
        if ($score >= 40) {
            return self::INTENT_WARM;
        }

        return self::INTENT_COLD;
    }

    public function applyScore(int $score): void
    {
        $this->lead_score = max(0, min(100, $score));
        $this->intent_band = self::intentBandFromScore($this->lead_score);
    }

    public function scopeHot($query)
    {
        return $query->where('intent_band', self::INTENT_HOT);
    }

    public function scopeActivePipeline($query)
    {
        return $query->whereNotIn('stage', [self::STAGE_CONVERTED, self::STAGE_LOST]);
    }
}
