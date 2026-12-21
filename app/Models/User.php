<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\Models\Contracts\HasName;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Tymon\JWTAuth\Contracts\JWTSubject;
use App\Models\BuySellAdvert;
use App\Models\BuySellSavedAdvert;
use App\Models\BuySellAdvertView;
use App\Models\BuySellAdvertReport;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\CommunityPost;
use App\Models\Comment;
use App\Models\SavedPost;
use App\Models\UserReputation;
use App\Models\CommunityFollow;
use Illuminate\Support\Str;

class User extends Authenticatable implements FilamentUser, HasName, JWTSubject
{
    // use HasApiTokens, HasFactory, Notifiable;
    protected $appends = ['name'];

    protected static function booted(): void
    {
        static::creating(function (self $user) {
            if (empty($user->user_uid)) {
                $user->user_uid = Str::random(13);
            }
        });
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Check if user has admin permissions
        return $this->is_super_admin ||
            $this->can_manage_dashboard ||
            $this->can_manage_users ||
            $this->can_manage_listings ||
            $this->can_manage_categories;
    }

    /**
     * Check if user is admin.
     */
    public function isAdmin(): bool
    {
        return $this->role === 'admin'
            || (bool) $this->is_admin
            || (bool) $this->is_super_admin
            || (bool) $this->can_manage_dashboard
            || (bool) $this->can_manage_users
            || (bool) $this->can_manage_listings
            || (bool) $this->can_manage_categories;
    }

    /** Business admins handle template professional fill-in quotes (Clive). */
    public function isBusinessAdmin(): bool
    {
        return (bool) ($this->is_business_admin ?? false)
            || $this->isAdmin()
            || (bool) ($this->is_super_admin ?? false)
            || $this->canManageListings();
    }

    /**
     * Check if user is authenticated.
     */
    public function isAuthenticated(): bool
    {
        return auth()->check() && auth()->user()->id === $this->id;
    }

    /**
     * Get user's promoted adverts.
     */
    public function promotedAdverts()
    {
        return $this->hasMany(PromotedAdvert::class, 'user_id');
    }

    /**
     * Get user's favorite promoted adverts.
     */
    public function favoritePromotedAdverts()
    {
        return $this->belongsToMany(PromotedAdvert::class, 'promoted_advert_favorites', 'user_id', 'promoted_advert_id')
                    ->withTimestamps();
    }

    /**
     * The primary key associated with the table.
     *
     * @var string
     */
    protected $primaryKey = 'user_id';

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'users';

    /**
     * Get the database connection for the model.
     *
     * @return \Illuminate\Database\Connection
     */
    public function getConnection()
    {
        $connection = parent::getConnection();
        $connection->setTablePrefix('');
        return $connection;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'user_uid',
        'first_name',
        'last_name',
        'email',
        'password',
        'email_verified_at',
        'group_id',
        'permissions',
        'is_super_admin',
        'can_manage_users',
        'can_manage_categories',
        'can_manage_listings',
        'can_manage_dashboard',
        'can_view_analytics',
        'can_view_security_logs',
        'is_business_admin',
        'timezone',
        'avatar',
        'kyc_status',
        'kyc_documents',
        'kyc_verified_at',
        'kyc_rejection_reason',
        'posts_count',
        'posts_limit',
        'last_post_at',
        'email_verified',
        'mobile_verified',
        'mobile_verified_at',
        'mobile_number',
        'address',
        'city',
        'country',
        'remember_token',
        'crypto_wallet_address',
        'crypto_network',
        'crypto_wallet_verified_at',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'password_reset_key',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'kyc_verified_at' => 'datetime',
        'mobile_verified_at' => 'datetime',
        'last_post_at' => 'datetime',
        'permissions' => 'array',
        'kyc_documents' => 'array',
        'is_super_admin' => 'boolean',
        'can_manage_users' => 'boolean',
        'can_manage_categories' => 'boolean',
        'can_manage_listings' => 'boolean',
        'can_manage_dashboard' => 'boolean',
        'can_view_analytics' => 'boolean',
        'can_view_security_logs' => 'boolean',
        'email_verified' => 'boolean',
        'mobile_verified' => 'boolean',
        'crypto_wallet_verified_at' => 'datetime',
    ];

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

    public function getFilamentName(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function getNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id', 'group_id');
    }

    /**
     * Check if user has a specific permission
     */
    public function hasPermission(string $permission): bool
    {
        // Super admin has all permissions
        if ($this->is_super_admin) {
            return true;
        }

        // Check user-specific permissions
        if (is_array($this->permissions) && in_array($permission, $this->permissions)) {
            return true;
        }

        // Check group permissions
        if ($this->group) {
            if (is_array($this->group->permissions) && in_array($permission, $this->group->permissions)) {
                return true;
            }
        }

        // Check specific permission flags
        return match($permission) {
            'manage_users' => $this->can_manage_users,
            'manage_categories' => $this->can_manage_categories,
            'manage_listings' => $this->can_manage_listings,
            'manage_dashboard' => $this->can_manage_dashboard,
            'view_analytics' => $this->can_view_analytics,
            'view_security_logs' => (bool) ($this->can_view_security_logs ?? false),
            default => false,
        };
    }

    /** Super Admin + IT: view all login attempts and locations */
    public function canViewSecurityLogs(): bool
    {
        return (bool) $this->is_super_admin || (bool) ($this->can_view_security_logs ?? false);
    }

    /**
     * Check if user can manage other users
     */
    public function canManageUsers(): bool
    {
        return $this->hasPermission('manage_users');
    }

    /**
     * Check if user can manage categories
     */
    public function canManageCategories(): bool
    {
        return $this->hasPermission('manage_categories');
    }

    /**
     * Check if user can manage listings
     */
    public function canManageListings(): bool
    {
        return $this->hasPermission('manage_listings');
    }

    /**
     * Check if user has completed KYC verification
     */
    public function isKycVerified(): bool
    {
        // KYC is deactivated for now, return true
        return true;
        
        // Original logic (commented out):
        // return $this->kyc_status === 'verified' && $this->kyc_verified_at !== null;
    }

    /**
     * Check if user can access website features (no longer requires KYC)
     */
    public function canAccessWebsite(): bool
    {
        // Only require email verification for basic access
        return $this->email_verified;
    }

    /**
     * Check if user can post listings
     */
    public function canPostListing(): bool
    {
        // Check if user has reached posting limit
        if ($this->posts_count >= $this->posts_limit) {
            // Allow unlimited posting if KYC is verified
            if ($this->kyc_status === 'verified' && $this->kyc_verified_at !== null) {
                return true;
            }
            return false;
        }
        
        return true;
    }
    
    /**
     * Increment user's post count
     */
    public function incrementPostCount(): void
    {
        $this->increment('posts_count');
        $this->update(['last_post_at' => now()]);
    }

    /**
     * Check if user needs KYC verification (after reaching posting limit)
     */
    public function needsKycVerification(): bool
    {
        return $this->posts_count >= $this->posts_limit && $this->kyc_status === 'disabled';
    }

    /**
     * Enable KYC requirement for user
     */
    public function enableKycRequirement(): void
    {
        $this->update(['kyc_status' => 'pending']);
    }

    /**
     * Check if user's email is verified
     */
    public function isEmailVerified(): bool
    {
        return $this->email_verified && $this->email_verified_at !== null;
    }

    /**
     * Check if user's mobile is verified
     */
    public function isMobileVerified(): bool
    {
        return $this->mobile_verified && $this->mobile_verified_at !== null;
    }

    /**
     * Verify user's email
     */
    public function verifyEmail(): void
    {
        $this->update([
            'email_verified' => true,
            'email_verified_at' => now()
        ]);
    }

    /**
     * Verify user's mobile
     */
    public function verifyMobile(): void
    {
        $this->update([
            'mobile_verified' => true,
            'mobile_verified_at' => now()
        ]);
    }

    /**
     * Submit KYC documents for verification
     */
    public function submitKyc(array $documents): void
    {
        $this->kyc_documents = $documents;
        $this->kyc_status = 'submitted';
        $this->kyc_rejection_reason = null;
        $this->save();
    }

    /**
     * Approve KYC verification
     */
    public function approveKyc(): void
    {
        $this->kyc_status = 'verified';
        $this->kyc_verified_at = now();
        $this->kyc_rejection_reason = null;
        $this->save();
    }

    /**
     * Reject KYC verification
     */
    public function rejectKyc(string $reason): void
    {
        $this->kyc_status = 'rejected';
        $this->kyc_rejection_reason = $reason;
        $this->save();
    }

    /**
     * Get user's Buy & Sell adverts
     */
    public function buySellAdverts()
    {
        return $this->hasMany(BuySellAdvert::class, 'user_id');
    }

    /**
     * Get user's saved Buy & Sell adverts
     */
    public function savedBuySellAdverts()
    {
        return $this->hasManyThrough(
            BuySellAdvert::class,
            BuySellSavedAdvert::class,
            'user_id',
            'advert_id',
            'id'
        );
    }

    /**
     * Get user's Buy & Sell saved adverts relationship
     */
    public function buySellSavedAdverts()
    {
        return $this->hasMany(BuySellSavedAdvert::class, 'user_id');
    }

    /**
     * Get user's Buy & Sell views
     */
    public function buySellAdvertViews()
    {
        return $this->hasMany(BuySellAdvertView::class, 'user_id');
    }

    /**
     * Get user's Buy & Sell reports
     */
    public function buySellAdvertReports()
    {
        return $this->hasMany(BuySellAdvertReport::class, 'reporter_id');
    }

    /**
     * Get user's community memberships
     */
    public function communityMemberships()
    {
        return $this->hasMany(CommunityMember::class, 'user_id');
    }

    /**
     * Get communities the user is a member of
     */
    public function communities()
    {
        return $this->belongsToMany(Community::class, 'community_members', 'user_id', 'community_id')
                    ->withPivot('role', 'joined_at')
                    ->withTimestamps();
    }

    /**
     * Get communities the user follows
     */
    public function followedCommunities()
    {
        return $this->belongsToMany(Community::class, 'community_follows', 'user_id', 'community_id')
                    ->withPivot('followed_at')
                    ->withTimestamps();
    }

    /**
     * Get user's community posts
     */
    public function communityPosts()
    {
        return $this->hasMany(CommunityPost::class, 'user_id', 'user_id');
    }

    /**
     * Get user's comments
     */
    public function comments()
    {
        return $this->hasMany(Comment::class, 'user_id');
    }

    /**
     * Get user's saved posts
     */
    public function savedPosts()
    {
        return $this->hasMany(SavedPost::class, 'user_id');
    }

    /**
     * Get user's reputation record
     */
    public function reputation()
    {
        return $this->hasOne(UserReputation::class, 'user_id');
    }

    /**
     * Get or create user's reputation record
     */
    public function getReputation()
    {
        if ($this->relationLoaded('reputation') && $this->reputation) {
            return $this->reputation;
        }

        $existing = $this->reputation()->first();
        if ($existing) {
            return $existing;
        }

        return $this->reputation()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $this->user_id,
            'reputation_score' => 0,
            'posts_count' => 0,
            'comments_count' => 0,
            'helpful_count' => 0,
            'communities_count' => 0,
            'positive_reviews' => 0,
            'negative_reviews' => 0,
            'flags_received' => 0,
            'completed_deals' => 0,
            'badges' => [],
        ]);
    }

    /**
     * Check if user is a member of a community
     */
    public function isMemberOf($communityId)
    {
        return $this->communities()->where('community_id', $communityId)->exists();
    }

    /**
     * Check if user follows a community
     */
    public function followsCommunity($communityId)
    {
        return $this->followedCommunities()->where('community_id', $communityId)->exists();
    }

    /**
     * Check if user is a moderator of a community
     */
    public function isModeratorOf($communityId)
    {
        return $this->communityMemberships()
                    ->where('community_id', $communityId)
                    ->whereIn('role', ['moderator', 'admin'])
                    ->exists();
    }

    /**
     * Check if user is an admin of a community
     */
    public function isAdminOf($communityId)
    {
        return $this->communityMemberships()
                    ->where('community_id', $communityId)
                    ->where('role', 'admin')
                    ->exists();
    }
}
