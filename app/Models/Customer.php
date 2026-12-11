<?php

namespace App\Models;

use App\Helpers\FileUploadHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable implements JWTSubject
{
    // SoftDeletes (B15): a deleted account leaves a `deleted_at` tombstone so
    // the app can tell "deleted" from "never existed". Default query scoping
    // now excludes trashed customers everywhere, so a deleted user vanishes
    // from listings, chat and search; login re-includes them with withTrashed()
    // only to return a distinct "this account is deleted" message.
    use HasFactory, HasApiTokens, SoftDeletes;
    
    protected $appends = ['name'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updated(function (Customer $customer) {
            if ($customer->wasChanged(['first_name', 'last_name'])) {
                \App\Support\LinkedUserRow::syncNames($customer);
            }
        });
    }
    
    /**
     * The primary key associated with the table.
     *
     * @var string
     */
    protected $primaryKey = 'customer_id';

    /**
     * Guard for the model
     *
     * @var string
     */
    protected $guard = 'api';

     /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'customer';

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
        'two_factor_recovery_codes' => 'array',
        'notification_prefs' => 'array',
        'kyc_documents' => 'array',
        'kyc_verified_at' => 'datetime',
        'crypto_wallet_verified_at' => 'datetime',
        'deletion_requested_at' => 'datetime',
        'business_kyc_deadline_at' => 'datetime',
        'business_kyc_reverted_at' => 'datetime',
        'is_restricted' => 'boolean',
    ];

    /** A deletion request is awaiting admin approval. */
    public function hasPendingDeletionRequest(): bool
    {
        return $this->deletion_requested_at !== null;
    }

    /**
     * The server's answer to "is this a business account?" (Site Review issue 2).
     * Signed up as a business, or upgraded by creating a business profile, and not moved
     * back to an ordinary account for missing the verification deadline.
     */
    public function isBusinessAccount(): bool
    {
        if (! empty($this->business_kyc_reverted_at)) {
            return false;
        }
        if (($this->user_type ?? 'basic') === 'business') {
            return true;
        }

        return \App\Models\CustomerBusiness::where('customer_id', $this->customer_id)->exists();
    }

    public function isKycVerified(): bool
    {
        $status = $this->kyc_status ?? 'not_verified';
        if ($status === 'disabled') {
            return true;
        }

        return $status === 'verified' && ! empty($this->kyc_verified_at);
    }

    public function isEmailVerified(): bool
    {
        return ! empty($this->email_verified_at);
    }

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function getAvatarAttribute($value)
    {
        $fileUpload = new FileUploadHelper();
        return $fileUpload->getFile($value, 'avatar');
    }

    /**
     * The relationships that should always be loaded.
     *
     * @var array
     */
    protected $with = ['currency'];

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_id', 'currency_id');
    }

    public function location()
    {
        return $this->belongsTo(Location::class, 'customer_id', 'customer_id');
    }

    public function getNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    /**
     * Get the candidate profile for the customer.
     */
    public function candidateProfile()
    {
        return $this->hasOne(CandidateProfile::class, 'customer_id', 'customer_id');
    }

    /**
     * Get the referral created by this customer
     */
    public function referral()
    {
        return $this->hasOne(Referral::class, 'referrer_id', 'customer_id');
    }

    /**
     * Get user referrals where this customer is the referrer
     */
    public function sentReferrals()
    {
        return $this->hasMany(UserReferral::class, 'referrer_user_id', 'customer_id');
    }

    /**
     * Get user referrals where this customer was referred
     */
    public function receivedReferral()
    {
        return $this->hasOne(UserReferral::class, 'referred_user_id', 'customer_id');
    }

    /**
     * Get all referral activities for this customer
     */
    public function referralActivities()
    {
        return $this->hasMany(UserReferral::class, 'referrer_user_id', 'customer_id')
                   ->orWhere('referred_user_id', $this->customer_id);
    }

    /**
     * Check if customer is authenticated.
     */
    public function isAuthenticated(): bool
    {
        return auth('api')->check() && auth('api')->user()->customer_id === $this->customer_id;
    }

    /**
     * Check if customer is admin.
     */
    public function isAdmin(): bool
    {
        return $this->email === 'admin@worldwideadverts.com'
            || (int) $this->customer_id === 1
            || (bool) ($this->is_admin ?? false)
            || (bool) ($this->is_super_admin ?? false)
            || in_array(strtolower((string) ($this->role ?? '')), ['admin', 'super_admin', 'superadmin'], true);
    }

    /**
     * Find user by email or phone
     */
    public static function findByEmailOrPhone($email = null, $phone = null)
    {
        if (!$email && !$phone) {
            return null;
        }

        $query = static::query();

        if ($email) {
            $query->orWhere('email', $email);
        }

        if ($phone) {
            $query->orWhere('phone_number', $phone);
        }

        return $query->first();
    }

    /**
     * Search users by email or phone with partial matching
     */
    public static function searchByEmailOrPhone($search)
    {
        if (!$search) {
            return collect();
        }

        return static::where(function($query) use ($search) {
            $query->where('email', 'LIKE', "%{$search}%")
                  ->orWhere('phone_number', 'LIKE', "%{$search}%");
        })
        ->select('customer_id', 'first_name', 'last_name', 'email', 'phone_number')
        ->limit(10)
        ->get();
    }
}
