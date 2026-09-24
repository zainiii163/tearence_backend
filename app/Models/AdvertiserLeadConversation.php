<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class AdvertiserLeadConversation extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_HANDED_OFF = 'handed_off';

    protected $fillable = [
        'advertiser_lead_id',
        'session_token',
        'status',
        'source_page',
        'utm',
        'user_agent',
        'messages_count',
        'last_drop_off_step',
        'packages_shown',
        'packages_clicked',
        'last_message_at',
    ];

    protected $casts = [
        'utm' => 'array',
        'packages_shown' => 'array',
        'packages_clicked' => 'array',
        'messages_count' => 'integer',
        'last_message_at' => 'datetime',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(AdvertiserLead::class, 'advertiser_lead_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AdvertiserLeadMessage::class, 'conversation_id');
    }

    public static function generateToken(): string
    {
        return Str::random(48);
    }
}
