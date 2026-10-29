<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DeveloperApiKey extends Model
{
    public const PREFIX = 'wwa_live_';

    public const MAX_ACTIVE_PER_ACCOUNT = 5;

    protected $fillable = ['customer_id', 'name', 'key_prefix', 'last_four', 'key_hash', 'last_used_at', 'revoked_at'];

    protected $hidden = ['key_hash'];

    protected $casts = [
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'customer_id');
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at');
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Create a key for the customer. Returns [model, plain key]; the plain key is never stored.
     */
    public static function issue(int $customerId, string $name): array
    {
        $plain = self::PREFIX.Str::random(40);

        $key = self::create([
            'customer_id' => $customerId,
            'name' => $name,
            'key_prefix' => substr($plain, 0, 13),
            'last_four' => substr($plain, -4),
            'key_hash' => self::hash($plain),
        ]);

        return [$key, $plain];
    }

    public static function findActive(string $plain): ?self
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        return self::active()->where('key_hash', self::hash($plain))->first();
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'masked_key' => $this->key_prefix.'…'.$this->last_four,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
