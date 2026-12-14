<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class BookAdvertPurchase extends Model
{
    protected $table = 'book_advert_purchases';

    protected $guarded = [];

    protected $casts = [
        'price_paid' => 'decimal:2',
        'fee_percent' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'seller_amount' => 'decimal:2',
        'download_token_expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $purchase) {
            if (empty($purchase->download_token)) {
                $purchase->download_token = Str::random(40);
                $purchase->download_token_expires_at = now()->addDays(self::downloadDays());
            }
        });
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class, 'book_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id', 'user_id');
    }

    public static function downloadLimit(): int
    {
        return max(1, (int) config('commerce.book_download_limit', 5));
    }

    public static function downloadDays(): int
    {
        return max(1, (int) config('commerce.book_download_days', 30));
    }

    public function downloadsLeft(): int
    {
        return max(0, self::downloadLimit() - (int) ($this->download_attempts ?? 0));
    }

    /** Paid, not expired, and the link has not been used up (Clive, Dec 2026). */
    public function isDownloadValid(): bool
    {
        return $this->payment_status === 'completed'
            && $this->download_token
            && $this->download_token_expires_at
            && $this->download_token_expires_at->isFuture()
            && $this->downloadsLeft() > 0;
    }

    public function markCompleted(string $paymentMethod = 'paypal'): void
    {
        $this->payment_status = 'completed';
        $this->payment_method = $paymentMethod;
        if (empty($this->download_token)) {
            $this->download_token = Str::random(40);
        }
        $this->download_token_expires_at = now()->addDays(self::downloadDays());
        $this->save();
    }
}
