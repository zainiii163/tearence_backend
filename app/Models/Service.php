<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

class Service extends Model
{
    use HasFactory;

    protected $table = 'services';

    protected $fillable = [
        'user_id',
        'service_provider_id',
        'category_id',
        'title',
        'slug',
        'tagline',
        'description',
        'whats_included',
        'whats_not_included',
        'requirements',
        'service_type',
        'starting_price',
        'currency',
        'starting_price_usd',
        'delivery_time',
        'availability',
        'country',
        'city',
        'latitude',
        'longitude',
        'service_area_radius',
        'views',
        'enquiries',
        'rating',
        'review_count',
        'status',
        'promotion_type',
        'promotion_expires_at',
        'is_verified',
        'languages',
    ];

    protected $casts = [
        'starting_price' => 'decimal:2',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'service_area_radius' => 'integer',
        'views' => 'integer',
        'enquiries' => 'integer',
        'rating' => 'decimal:2',
        'review_count' => 'integer',
        'promotion_expires_at' => 'datetime',
        'is_verified' => 'boolean',
        'whats_included' => 'array',
        'whats_not_included' => 'array',
        'requirements' => 'array',
        'availability' => 'array',
        'languages' => 'array',
    ];

    /** Marketplace sellers authenticate as Customer; user_id stores customer_id. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'user_id', 'customer_id');
    }

    public function serviceProvider(): BelongsTo
    {
        return $this->belongsTo(ServiceProvider::class, 'service_provider_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'category_id');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(ServicePackage::class)->active()->ordered();
    }

    public function promotions(): HasMany
    {
        return $this->hasMany(ServicePromotion::class);
    }

    public function activePromotion(): HasMany
    {
        return $this->promotions()->active();
    }

    public function addons(): HasMany
    {
        return $this->hasMany(ServiceAddon::class)->active()->ordered();
    }

    public function media(): HasMany
    {
        return $this->hasMany(ServiceMedia::class)->ordered();
    }

    public function thumbnail(): HasMany
    {
        return $this->media()->thumbnail();
    }

    public function getThumbnailAttribute()
    {
        return $this->media()->thumbnail()->first();
    }

    public function images(): HasMany
    {
        return $this->media()->images();
    }

    public function videos(): HasMany
    {
        return $this->media()->videos();
    }

    public function documents(): HasMany
    {
        return $this->media()->documents();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ServiceReview::class);
    }

    public function approvedReviews(): HasMany
    {
        return $this->reviews()->where('status', 'approved');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ServiceActivity::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return \App\Support\PublicAdvertVisibility::apply($query)->where('status', 'active');
    }

    /**
     * Allow /services/{id} and /services/{slug} detail URLs.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $field = $field ?: $this->getRouteKeyName();

        return $this->newQuery()
            ->where($field, $value)
            ->orWhere('slug', $value)
            ->orWhere($this->getKeyName(), $value)
            ->firstOrFail();
    }

    public function scopePromoted(Builder $query): Builder
    {
        return $query->whereIn('promotion_type', ['promoted', 'featured', 'sponsored', 'network_boost'])
                    ->where(function ($q) {
                        $q->whereNull('promotion_expires_at')
                          ->orWhere('promotion_expires_at', '>', now());
                    });
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->whereIn('promotion_type', ['featured', 'sponsored', 'network_boost'])
                    ->where(function ($q) {
                        $q->whereNull('promotion_expires_at')
                          ->orWhere('promotion_expires_at', '>', now());
                    });
    }

    public function scopeByCategory(Builder $query, $categoryId): Builder
    {
        return $query->where('category_id', $categoryId);
    }

    public function scopeByCountry(Builder $query, $country): Builder
    {
        return $query->where('country', $country);
    }

    public function scopeByType(Builder $query, $type): Builder
    {
        return $query->where('service_type', $type);
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('is_verified', true);
    }

    public function getFormattedPriceAttribute(): string
    {
        return number_format($this->starting_price, 2);
    }

    public function getProviderNameAttribute(): string
    {
        return $this->serviceProvider?->getFullNameAttribute() ?: $this->user?->name ?: '';
    }

    public function getProviderPhotoAttribute(): string
    {
        return $this->serviceProvider?->getProfilePhotoAttribute() ?: $this->user?->avatar ?: '';
    }

    public function getThumbnailUrlAttribute(): string
    {
        return $this->thumbnail?->getFullUrlAttribute() ?: '';
    }

    public function incrementViews(): void
    {
        $this->increment('views');
    }

    public function incrementEnquiries(): void
    {
        $this->increment('enquiries');
    }

    public function isPromoted(): bool
    {
        return in_array($this->promotion_type, ['promoted', 'featured', 'sponsored', 'network_boost']) &&
               (!$this->promotion_expires_at || $this->promotion_expires_at > now());
    }

    public function getPromotionBadgeAttribute(): string
    {
        return match($this->promotion_type) {
            'promoted' => 'Promoted',
            'featured' => 'Featured',
            'sponsored' => 'Sponsored',
            'network_boost' => 'Top Spotlight',
            default => '',
        };
    }

    private const SEARCH_STOP_WORDS = ['a', 'an', 'and', 'the', 'for', 'of', 'to', 'in', 'on', 'my', 'me', 'i', 'need', 'want', 'with', 'service', 'services'];

    /**
     * Words to search on: lowercased, stop words dropped, simple plurals reduced
     * ("logos" -> "logo", "agencies" -> "agenc") so near matches still count.
     */
    public static function searchWords(?string $term): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $term), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach ($words as $w) {
            if (mb_strlen($w) < 2 || in_array($w, self::SEARCH_STOP_WORDS, true)) {
                continue;
            }
            if (mb_strlen($w) > 4 && str_ends_with($w, 'ies')) {
                $w = mb_substr($w, 0, -3);
            } elseif (mb_strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss')) {
                $w = mb_substr($w, 0, -1);
            }
            $out[$w] = true;
        }

        return array_slice(array_keys($out), 0, 6);
    }

    private static function likeTerm(string $word): string
    {
        return '%'.addcslashes($word, '%_\\').'%';
    }

    // Search: any word in the title, tagline, description or category name
    public function scopeSearch($query, $term)
    {
        $words = self::searchWords($term);
        if (! $words) {
            return $query;
        }

        return $query->where(function ($q) use ($words) {
            foreach ($words as $word) {
                $like = self::likeTerm($word);
                $q->orWhere('title', 'LIKE', $like)
                    ->orWhere('tagline', 'LIKE', $like)
                    ->orWhere('description', 'LIKE', $like)
                    ->orWhereHas('category', function ($c) use ($like) {
                        $c->where('name', 'LIKE', $like)
                            ->orWhere('slug', 'LIKE', $like)
                            ->orWhereHas('parent', fn ($p) => $p->where('name', 'LIKE', $like));
                    });
            }
        });
    }

    /**
     * Closest matches first: the whole phrase in the title, then how many words hit the
     * title, tagline, category and description.
     */
    public function scopeOrderByRelevance($query, $term)
    {
        $words = self::searchWords($term);
        if (! $words) {
            return $query;
        }

        $parts = ['(CASE WHEN services.title LIKE ? THEN 20 ELSE 0 END)'];
        $bindings = [self::likeTerm(trim(mb_strtolower((string) $term)))];
        foreach ($words as $word) {
            $like = self::likeTerm($word);
            $parts[] = '(CASE WHEN services.title LIKE ? THEN 6 ELSE 0 END)';
            $parts[] = '(CASE WHEN services.tagline LIKE ? THEN 3 ELSE 0 END)';
            $parts[] = '(CASE WHEN EXISTS (SELECT 1 FROM service_categories sc LEFT JOIN service_categories sp ON sp.id = sc.parent_id
                WHERE sc.id = services.category_id AND (sc.name LIKE ? OR sp.name LIKE ?)) THEN 4 ELSE 0 END)';
            $parts[] = '(CASE WHEN services.description LIKE ? THEN 1 ELSE 0 END)';
            array_push($bindings, $like, $like, $like, $like, $like);
        }

        return $query->orderByRaw('('.implode(' + ', $parts).') DESC', $bindings);
    }
}
