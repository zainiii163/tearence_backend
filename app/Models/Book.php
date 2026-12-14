<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Book extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'price' => 'decimal:2',
        'is_free' => 'boolean',
        'publication_date' => 'date',
        'expires_at' => 'datetime',
        'additional_images' => 'array',
        'purchase_links' => 'array',
        'sample_files' => 'array',
        'verified_author' => 'boolean',
    ];

    public const CONTENT_KINDS = [
        'book' => 'Book',
        'course' => 'Course',
        'guide' => 'Book guide',
        'manual' => 'Manual',
        'advert' => 'Advert',
    ];

    /** How a book is sold (Clive, Dec 2026). */
    public const SOLD_BY = [
        'wwa' => 'Worldwide Adverts (WWA keeps the full price)',
        'seller' => 'Seller on WWA (WWA takes its commission)',
        'advert' => 'Advert (buyer is sent to another site)',
    ];

    private static ?bool $hasSoldByColumn = null;

    public static function hasSoldByColumn(): bool
    {
        return self::$hasSoldByColumn ??= \Illuminate\Support\Facades\Schema::hasColumn('books', 'sold_by');
    }

    protected $appends = ['cover_image_url'];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($book) {
            if (empty($book->status)) {
                // User submissions await publication; admins can set active in Filament.
                $book->status = 'pending';
            }
            if (empty($book->content_kind)) {
                $book->content_kind = 'book';
            }
            if (! isset($book->is_free) && isset($book->price)) {
                $book->is_free = ((float) $book->price) <= 0;
            }
        });

        // Keep "sold by" and the advert content kind in step: an advert is never sold on WWA.
        static::saving(function ($book) {
            if (! self::hasSoldByColumn()) {
                return;
            }
            if (empty($book->sold_by) || ! array_key_exists($book->sold_by, self::SOLD_BY)) {
                $book->sold_by = $book->content_kind === 'advert' ? 'advert' : 'seller';
            } elseif ($book->isDirty('content_kind') && ! $book->isDirty('sold_by')) {
                // A member switching their listing to or from an advert changes how it is sold.
                if ($book->content_kind === 'advert') {
                    $book->sold_by = 'advert';
                } elseif ($book->sold_by === 'advert') {
                    $book->sold_by = 'seller';
                }
            }
            if ($book->sold_by === 'advert') {
                $book->content_kind = 'advert';
            } elseif ($book->content_kind === 'advert') {
                $book->content_kind = 'book';
            }
        });
    }

    public function soldByType(): string
    {
        if ($this->content_kind === 'advert') {
            return 'advert';
        }

        return in_array($this->sold_by, ['wwa', 'seller'], true) ? $this->sold_by : 'seller';
    }

    /**
     * Who gets what from a sale: WWA keeps everything for its own books, otherwise the
     * normal platform commission applies and the rest goes to the seller.
     *
     * @return array{fee_percent: float, platform_fee: float, seller_amount: float}
     */
    public function feeSplit(float|int|string $price): array
    {
        if ($this->soldByType() === 'wwa') {
            $total = round((float) $price, 2);

            return ['fee_percent' => 100.0, 'platform_fee' => $total, 'seller_amount' => 0.0];
        }

        return \App\Helpers\PlatformFeeHelper::split($price);
    }

    /**
     * Seller shown on the book page: WWA itself, the listing member's business page, or
     * nothing for adverts.
     *
     * @return array{type: string, name: string, business_id: ?int, business_slug: ?string}|null
     */
    public function sellerInfo(): ?array
    {
        $type = $this->soldByType();
        if ($type === 'advert') {
            return null;
        }
        if ($type === 'wwa') {
            return ['type' => 'wwa', 'name' => 'Worldwide Adverts', 'business_id' => null, 'business_slug' => null];
        }

        $email = $this->user?->email;
        $business = null;
        if ($email) {
            $customerId = \Illuminate\Support\Facades\DB::table('customer')->where('email', $email)->value('customer_id');
            if ($customerId) {
                $business = \Illuminate\Support\Facades\DB::table('customer_business')
                    ->where('customer_id', $customerId)
                    ->orderBy('id')
                    ->first(['id', 'business_name', 'slug']);
            }
        }

        $name = $business->business_name
            ?? trim(($this->user->first_name ?? '').' '.($this->user->last_name ?? ''))
            ?: ($this->author_name ?: 'Seller');

        return [
            'type' => 'seller',
            'name' => $name,
            'business_id' => $business ? (int) $business->id : null,
            'business_slug' => $business->slug ?? null,
        ];
    }

    public function scopeCoursesAndGuides($query)
    {
        return $query->whereIn('content_kind', ['course', 'guide', 'manual']);
    }

    public function scopeOfKind($query, $kind)
    {
        if (is_array($kind)) {
            return $query->whereIn('content_kind', $kind);
        }

        return $query->where('content_kind', $kind);
    }

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'books';

    /**
     * Get the user that posted the book.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    /**
     * Get the author of the book.
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    /**
     * Get the analytics for the book.
     */
    public function analytics(): MorphMany
    {
        return $this->morphMany(AnalyticsReport::class, 'analyzable');
    }

    /**
     * Get the upsells for the book.
     */
    public function upsells(): HasMany
    {
        return $this->hasMany(BookUpsell::class);
    }

    /**
     * Get the saves/favorites for the book.
     */
    public function saves(): HasMany
    {
        return $this->hasMany(BookSave::class);
    }

    /**
     * Scope a query to only include active books.
     */
    public function scopeActive($query)
    {
        return \App\Support\PublicAdvertVisibility::apply($query)->where('status', 'active');
    }

    /**
     * Scope a query to get promoted books.
     */
    public function scopePromoted($query)
    {
        return $query->whereIn('advert_type', ['promoted', 'featured', 'sponsored', 'top_category']);
    }

    /**
     * Scope a query to get books by genre.
     */
    public function scopeByGenre($query, $genre)
    {
        return $query->where('genre', $genre);
    }

    /**
     * Scope a query to get books by country.
     */
    public function scopeByCountry($query, $country)
    {
        return $query->where('country', $country);
    }

    /**
     * Increment the view count.
     */
    public function incrementViews()
    {
        $this->increment('views_count');
    }

    /**
     * Increment the save count.
     */
    public function incrementSaves()
    {
        $this->increment('saves_count');
    }

    /**
     * Get the formatted price.
     */
    public function getFormattedPriceAttribute()
    {
        return number_format($this->price, 2) . ' ' . $this->currency;
    }

    /**
     * Get the cover image URL.
     */
    public function getCoverImageUrlAttribute()
    {
        if (!$this->cover_image) {
            return asset('placeholder.png');
        }

        if (str_starts_with($this->cover_image, 'http://') || str_starts_with($this->cover_image, 'https://')) {
            return $this->cover_image;
        }

        return asset('storage/' . ltrim($this->cover_image, '/'));
    }
}
