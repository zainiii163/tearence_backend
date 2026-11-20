<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class BusinessTemplate extends Model
{
    use HasFactory;

    protected $table = 'business_templates';

    protected $fillable = [
        'user_id',
        'seller_name',
        'title',
        'slug',
        'blurb',
        'description',
        'vertical',
        'category_slug',
        'headline',
        'section_description',
        'price',
        'price_label',
        'currency',
        'template_type',
        'preview_image',
        'file_url',
        'status',
        'is_catalog',
        'is_premium',
        'premium_until',
        'premium_fee_paid',
        'sort_order',
        'views',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'premium_fee_paid' => 'decimal:2',
        'is_catalog' => 'boolean',
        'is_premium' => 'boolean',
        'premium_until' => 'datetime',
        'views' => 'integer',
        'sort_order' => 'integer',
    ];

    protected $appends = ['display_price', 'is_premium_active', 'seller_name'];

    /** Who is selling it: their business name when they have one. Platform templates have no seller. */
    public function getSellerNameAttribute(): ?string
    {
        if (! empty($this->attributes['seller_name'])) {
            return $this->attributes['seller_name'];
        }
        if (! $this->user_id) {
            return null;
        }
        try {
            return \App\Models\CustomerBusiness::where('customer_id', $this->user_id)->orderBy('id')->value('business_name');
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function getDisplayPriceAttribute(): string
    {
        if (!empty($this->price_label)) {
            return $this->price_label;
        }

        $symbol = $this->currency === 'GBP' ? '£' : ($this->currency === 'EUR' ? '€' : '$');
        $amount = number_format((float) $this->price, 0);

        return "From {$symbol}{$amount}";
    }

    public function getIsPremiumActiveAttribute(): bool
    {
        if (!array_key_exists('is_premium', $this->attributes) || !$this->attributes['is_premium']) {
            return false;
        }

        if (empty($this->attributes['premium_until'])) {
            return true;
        }

        try {
            return $this->premium_until && $this->premium_until->isFuture();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function scopePremiumActive(Builder $query): Builder
    {
        return $query->where('is_premium', true)
            ->where(function (Builder $q) {
                $q->whereNull('premium_until')
                    ->orWhere('premium_until', '>', now());
            });
    }

    public function scopeForCategory(Builder $query, string $vertical, ?string $categorySlug = null): Builder
    {
        $query->where('vertical', $vertical);

        if ($categorySlug && $categorySlug !== '') {
            $query->where(function (Builder $q) use ($categorySlug) {
                $q->where('category_slug', $categorySlug)
                    ->orWhere('category_slug', 'default');
            });
        }

        return $query;
    }

    public function applyPremium(?int $days = null, ?float $feePaid = null): void
    {
        $days = $days ?? TemplateSetting::premiumDurationDays();
        $base = ($this->premium_until && $this->premium_until->isFuture())
            ? $this->premium_until->copy()
            : now();

        $this->forceFill([
            'is_premium' => true,
            'premium_until' => $base->addDays($days),
            'premium_fee_paid' => $feePaid ?? TemplateSetting::premiumMonthlyFee(),
        ])->save();
    }

    public function clearPremium(): void
    {
        $this->forceFill([
            'is_premium' => false,
            'premium_until' => null,
        ])->save();
    }

    public static function makeSlug(string $title, string $vertical, string $categorySlug): string
    {
        $base = Str::slug("{$vertical}-{$categorySlug}-{$title}");
        $slug = $base;
        $i = 1;

        while (static::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }
}
