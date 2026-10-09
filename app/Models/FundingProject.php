<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FundingProject extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'title',
        'tagline',
        'project_type',
        'category',
        'description',
        'problem_solved',
        'vision_mission',
        'why_matters_now',
        'cover_image',
        'additional_images',
        'country',
        'region',
        'funding_goal',
        'currency',
        'minimum_contribution',
        'funding_model',
        'use_of_funds',
        'milestones',
        'team_members',
        'identity_verification',
        'business_registration_number',
        'website',
        'social_links',
        'pitch_video_url',
        'verification_documents',
        'is_verified',
        'is_active',
        'is_featured',
        'is_sponsored',
        'is_promoted',
        'current_funded',
        'backers_count',
        'views_count',
        'shares_count',
        'funding_deadline',
        'published_at',
        'status',
        'risk_level',
        'revenue_model',
        'forecasts',
        'risk_disclosures',
        'slug',
        'equity_offered_percent',
        'pre_money_valuation',
        'share_price',
        'investor_returns',
        'funds_status',
        'funds_released_amount',
        'funds_released_at',
        'funds_released_by',
        'payout_reference',
        'funds_admin_notes',
    ];

    /** Escrow states: backers' money is held by WWA until an admin releases or refunds it. */
    public const FUNDS_COLLECTING = 'collecting';
    public const FUNDS_TARGET_REACHED = 'target_reached';
    public const FUNDS_RELEASED = 'released';
    public const FUNDS_REFUNDED = 'refunded';

    protected $casts = [
        'additional_images' => 'array',
        'use_of_funds' => 'array',
        'milestones' => 'array',
        'team_members' => 'array',
        'social_links' => 'array',
        'verification_documents' => 'array',
        'is_verified' => 'boolean',
        'is_active' => 'boolean',
        'is_featured' => 'boolean',
        'is_sponsored' => 'boolean',
        'is_promoted' => 'boolean',
        'funding_goal' => 'decimal:2',
        'minimum_contribution' => 'decimal:2',
        'current_funded' => 'decimal:2',
        'funding_deadline' => 'datetime',
        'published_at' => 'datetime',
        'equity_offered_percent' => 'decimal:2',
        'pre_money_valuation' => 'decimal:2',
        'share_price' => 'decimal:2',
        'funds_released_amount' => 'decimal:2',
        'funds_released_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        $fk = Schema::hasColumn($this->getTable(), 'customer_id') ? 'customer_id' : 'user_id';

        return $this->belongsTo(Customer::class, $fk, 'customer_id');
    }

    /** @deprecated Prefer customer() — kept for API compatibility */
    public function user(): BelongsTo
    {
        return $this->customer();
    }

    public function pledges(): HasMany
    {
        return $this->hasMany(FundingPledge::class);
    }

    public function rewards(): HasMany
    {
        return $this->hasMany(FundingReward::class);
    }

    public function upsells(): HasMany
    {
        return $this->hasMany(FundingUpsell::class);
    }

    public function analytics(): HasMany
    {
        return $this->hasMany(FundingAnalytic::class);
    }

    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'funding_favorites');
    }

    public function backers(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'funding_pledges', 'funding_project_id', 'customer_id');
    }

    public function getAmountRaisedAttribute($value): float
    {
        if ($value !== null && $value !== '') {
            return (float) $value;
        }

        return (float) ($this->attributes['current_funded'] ?? 0);
    }

    public function getBackerCountAttribute($value): int
    {
        if ($value !== null && $value !== '') {
            return (int) $value;
        }

        return (int) ($this->attributes['backers_count'] ?? 0);
    }

    public function getFundingPercentageAttribute(): float
    {
        $goal = (float) ($this->funding_goal ?? 0);
        if ($goal == 0) {
            return 0;
        }

        return round(((float) $this->amount_raised / $goal) * 100, 2);
    }

    public function isFunded(): bool
    {
        return $this->current_funded >= $this->funding_goal;
    }

    public function getDaysRemainingAttribute(): ?int
    {
        $deadline = $this->funding_deadline ?? $this->funding_ends_at ?? null;
        if (! $deadline) {
            return null;
        }
        $days = now()->diffInDays($deadline, false);

        return max(0, (int) $days);
    }

    public function isActive(): bool
    {
        return $this->is_active
            && (!$this->funding_deadline || $this->funding_deadline->isFuture());
    }

    public function getCompletedPledgesAmount(): float
    {
        return $this->pledges()
            ->where('status', 'completed')
            ->sum('amount');
    }

    public function getCompletedPledgesCount(): int
    {
        return $this->pledges()
            ->where('status', 'completed')
            ->count();
    }

    /** Paid pledges WWA is still holding for this project (real money, not the display total). */
    public function heldAmount(): float
    {
        return (float) $this->pledges()
            ->where('status', 'completed')
            ->where('escrow_status', 'held')
            ->sum('amount');
    }

    public function canReleaseFunds(): bool
    {
        return $this->funds_status === self::FUNDS_TARGET_REACHED && $this->heldAmount() > 0;
    }

    public function canRefundBackers(): bool
    {
        return in_array($this->funds_status, [self::FUNDS_COLLECTING, self::FUNDS_TARGET_REACHED, null], true)
            && $this->heldAmount() > 0;
    }

    /** Move to target_reached once paid pledges cover the goal. Never moves backwards. */
    public function syncFundsStatus(): void
    {
        $status = $this->funds_status ?: self::FUNDS_COLLECTING;
        $goal = (float) $this->funding_goal;
        if ($status === self::FUNDS_COLLECTING && $goal > 0 && $this->getCompletedPledgesAmount() >= $goal) {
            $this->update(['funds_status' => self::FUNDS_TARGET_REACHED]);
        }
    }

    /**
     * Admin has paid the held money to the creator (outside the app, e.g. bank/PayPal payout)
     * and records it here. Returns the amount released.
     */
    public function releaseFunds(string $releasedBy, string $payoutReference, ?string $notes = null): float
    {
        if (! $this->canReleaseFunds()) {
            throw new \RuntimeException('Funds can only be released once the target is reached.');
        }

        return DB::transaction(function () use ($releasedBy, $payoutReference, $notes) {
            $amount = $this->heldAmount();
            $this->pledges()
                ->where('status', 'completed')
                ->where('escrow_status', 'held')
                ->update(['escrow_status' => 'released', 'escrow_released_at' => now()]);

            $this->update([
                'funds_status' => self::FUNDS_RELEASED,
                'funds_released_amount' => $amount,
                'funds_released_at' => now(),
                'funds_released_by' => $releasedBy,
                'payout_reference' => $payoutReference,
                'funds_admin_notes' => $notes,
            ]);

            return $amount;
        });
    }

    /** Admin refunded every held pledge (target missed or campaign cancelled). */
    public function refundBackers(string $refundedBy, ?string $notes = null): float
    {
        if (! $this->canRefundBackers()) {
            throw new \RuntimeException('There are no held funds to refund.');
        }

        return DB::transaction(function () use ($refundedBy, $notes) {
            $amount = $this->heldAmount();
            $this->pledges()
                ->where('status', 'completed')
                ->where('escrow_status', 'held')
                ->update(['escrow_status' => 'refunded', 'status' => 'refunded', 'refunded_at' => now()]);

            $this->update([
                'funds_status' => self::FUNDS_REFUNDED,
                'funds_released_by' => $refundedBy,
                'funds_admin_notes' => $notes,
                'is_active' => false,
            ]);

            return $amount;
        });
    }
}
