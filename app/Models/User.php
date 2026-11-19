<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUlids, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'avatar_path',
        'bio',
        'state_id',
        'city_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
    ];

    /** Defaults for new users (also set in the database), so they're right before the first save. */
    protected $attributes = [
        'role' => 'user',
        'status' => 'active',
        'staff_role_id' => null,
    ];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'staff_role_id' => 'integer',
            'status' => UserStatus::class,
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'rating_avg' => 'decimal:2',
            'rating_count' => 'integer',
            'password' => 'hashed',
            'email_chat_notifications' => 'boolean',
        ];
    }

    /**
     * The photo to show for this person: one they uploaded wins, otherwise their Google photo.
     * Works even when a query only selected some columns.
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes) => ! empty($attributes['avatar_path'])
            ? ImageStore::url($attributes['avatar_path'])
            : $value);
    }

    /* ------------------------------ relationships ----------------------------- */

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function shop(): HasOne
    {
        return $this->hasOne(Shop::class);
    }

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    public function identityVerifications(): HasMany
    {
        return $this->hasMany(IdentityVerification::class);
    }

    /** A check that passed the automatic steps and is waiting for our team. */
    public function pendingIdentityVerification(): HasOne
    {
        return $this->hasOne(IdentityVerification::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('status', 'pending'));
    }

    /**
     * Verified = identity approved by our team + a verified payout account. Turns the badge on
     * (Buy now, invoices for jobs). Safe to call any time.
     */
    public function refreshVerified(): void
    {
        $complete = $this->identityVerification()->exists()
            && $this->payoutAccounts()->where('is_default', true)->whereNotNull('verified_at')->exists();

        if ($complete) {
            static::query()->whereKey($this->id)->whereNull('verified_at')->update(['verified_at' => now()]);
        }
    }

    public function identityVerification(): HasOne
    {
        // The latest approved identity check.
        return $this->hasOne(IdentityVerification::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('status', 'approved'));
    }

    public function payoutAccounts(): HasMany
    {
        return $this->hasMany(PayoutAccount::class);
    }

    /** The verified bank account payouts go to. */
    public function defaultPayoutAccount(): HasOne
    {
        return $this->hasOne(PayoutAccount::class)
            ->where('is_default', true)
            ->whereNotNull('verified_at');
    }

    public function favorites(): BelongsToMany
    {
        return $this->belongsToMany(Listing::class, 'favorites')->withPivot('created_at');
    }

    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'blocks', 'user_id', 'blocked_user_id')->withPivot('created_at');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Order::class, 'buyer_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Order::class, 'seller_id');
    }

    public function reviewsReceived(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewee_id');
    }

    public function reviewsWritten(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    /* --------------------------------- helpers -------------------------------- */

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /** Staff = has a staff role (Super admin, Moderator, Finance…). What they can do comes from the role. */
    public function isStaff(): bool
    {
        // Read the raw value: some queries only select a few columns, and strict mode would throw.
        return ($this->getAttributes()['staff_role_id'] ?? null) !== null;
    }

    public function staffRole(): BelongsTo
    {
        return $this->belongsTo(StaffRole::class);
    }

    /** Can this person do that? See App\Support\StaffPermissions. Suspended staff can't do anything. */
    public function hasPermission(string $permission): bool
    {
        return $this->isStaff() && $this->isActive() && (bool) $this->staffRole?->allows($permission);
    }

    public function isSuperAdmin(): bool
    {
        return $this->isStaff() && (bool) $this->staffRole?->isSuperAdmin();
    }

    /**
     * Keeps the old role column (user / moderator / admin) and the staff role in step, whichever
     * is changed: older code and the `rezlify:staff` command set the role; the staff screens set
     * the staff role.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            // A new account starts with no staff role (null default): then the role column decides.
            if ($user->isDirty('staff_role_id') && ($user->exists || $user->staff_role_id !== null)) {
                $role = $user->staff_role_id ? StaffRole::find($user->staff_role_id) : null;
                $user->role = ! $role ? UserRole::User : ($role->isSuperAdmin() ? UserRole::Admin : UserRole::Moderator);
            } elseif ($user->isDirty('role')) {
                $user->staff_role_id = match ($user->role) {
                    UserRole::Admin => StaffRole::idFor(StaffRole::SUPER_ADMIN),
                    UserRole::Moderator => $user->getOriginal('role') === UserRole::Admin || ! $user->staff_role_id
                        ? StaffRole::idFor(StaffRole::MODERATOR)
                        : $user->staff_role_id,
                    default => null,
                };
            }
        });
    }

    /** Only verified, active sellers with a verified bank account get the Buy now button. */
    public function canReceivePayments(): bool
    {
        return $this->isVerified()
            && $this->isActive()
            && $this->defaultPayoutAccount !== null;
    }

    public function hasBlocked(User $other): bool
    {
        return $this->blockedUsers()->whereKey($other->getKey())->exists();
    }

    /** Recalculate the cached rating after a new review. */
    public function refreshRating(): void
    {
        $stats = $this->reviewsReceived()
            ->selectRaw('COUNT(*) AS total, COALESCE(AVG(rating), 0) AS average')
            ->first();

        $this->forceFill([
            'rating_count' => (int) $stats->total,
            'rating_avg' => round((float) $stats->average, 2),
        ])->save();
    }

    /** Forgot password: email a link to the website's reset page (not a Laravel page). */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\RezlifyEmail(
            'password_reset',
            'Reset your Rezlify password',
            'Reset your password',
            [
                'Someone (hopefully you) asked to reset the password for this account.',
                'The link works once, for the next 60 minutes. If you didn\'t ask for this, ignore this email. Your password won\'t change.',
            ],
            'Choose a new password',
            '/reset-password?'.http_build_query(['token' => $token, 'email' => $this->email]),
        ));
    }
}
