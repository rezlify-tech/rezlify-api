<?php

namespace App\Models;

use App\Enums\ShopStatus;
use App\Enums\SubscriptionStatus;
use App\Support\AppSettings;
use App\Support\Trades;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Shop extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'logo_path',
        'banner_path',
        'description',
        'state_id',
        'city_id',
        'address',
        'cac_number',
        'categories',
        'landmark',
        'latitude',
        'longitude',
        'opening_hours',
        'cac_document_path',
        'kind',
        'trade',
        'extra_trades',
        'service_modes',
        'travel_km',
        'years_experience',
        'services_status',
        'services_reason',
        'services_submitted_at',
    ];

    public const KIND_SHOP = 'shop';

    public const KIND_ARTISAN = 'artisan';

    /** Started as a professional (designer, developer, HR, CAC agent…). Works like an artisan: it offers services. */
    public const KIND_PROFESSIONAL = 'professional';

    protected function casts(): array
    {
        return [
            'stars_count' => 'integer',
            'business_verified_at' => 'datetime',
            'status' => ShopStatus::class,
            'categories' => 'array',
            'extra_trades' => 'array',
            'service_modes' => 'array',
            'travel_km' => 'integer',
            'years_experience' => 'integer',
            'services_submitted_at' => 'datetime',
            'services_approved_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'cac_verified_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
        ];
    }

    /* ------------------------------- artisans ------------------------------- */

    /*
     * A business can sell items, offer services (as an artisan), or both. Services have their
     * own review (services_status), so a shop that adds them only shows among artisans once checked.
     */
    public const SERVICES_PENDING = 'pending';

    public const SERVICES_ACTIVE = 'active';

    public const SERVICES_REJECTED = 'rejected';

    /** Its services are checked and showing: listed among artisans and bookable (when the business is live). */
    /** Ready-made offers at a fixed price, in the owner's order. */
    public function packages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ServicePackage::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Packages are for work done online: the business must offer it. */
    public function sellsPackages(): bool
    {
        return $this->offersServices() && in_array('online', $this->service_modes ?? [], true);
    }

    public function offersServices(): bool
    {
        return $this->trade !== null && $this->services_status === self::SERVICES_ACTIVE;
    }

    /** Kept for older code: "an artisan" now means "offers services". */
    public function isArtisan(): bool
    {
        return $this->offersServices();
    }

    /** Businesses whose services are checked (pair with live() for ones customers can see). */
    public function scopeOffersServices(Builder $query): Builder
    {
        return $query->whereNotNull('trade')->where('services_status', self::SERVICES_ACTIVE);
    }

    /**
     * What the business offers as an artisan (any review status), for pages and admin. Null if it has no services.
     *
     * @return array{trade: array|null, extraTrades: list<array>, modes: list<string>, travelKm: int|null, yearsExperience: int|null}|null
     */
    public function artisanDetails(): ?array
    {
        if ($this->trade === null) {
            return null;
        }
        $brief = fn (?array $t) => $t ? ['slug' => $t['slug'], 'name' => $t['name'], 'group' => $t['group'], 'groupName' => $t['groupName']] : null;

        return [
            'trade' => $brief(Trades::find($this->trade)),
            'extraTrades' => array_values(array_filter(array_map(fn ($s) => $brief(Trades::find($s)), $this->extra_trades ?? []))),
            'modes' => array_values($this->service_modes ?? []),
            'travelKm' => $this->travel_km,
            'yearsExperience' => $this->years_experience,
            'status' => $this->services_status,
        ];
    }

    /* ----------------------------- subscription ----------------------------- */

    /** Days a business keeps showing after its time ends, to give it a chance to renew. */
    public static function graceDays(): int
    {
        return (int) AppSettings::get('business_grace_days');
    }

    /** Approved businesses whose time ended and whose grace days are over: their ads are hidden. */
    public function scopeLapsed(Builder $query): Builder
    {
        if (! AppSettings::subscriptionsOn()) {
            return $query->whereRaw('1 = 0'); // free for now: nothing lapses
        }

        return $query->where('status', ShopStatus::Active)
            ->whereNotNull('subscription_ends_at')
            ->where('subscription_ends_at', '<', now()->subDays(static::graceDays()));
    }

    /** Approved and showing (not lapsed): the businesses customers can see. */
    public function scopeLive(Builder $query): Builder
    {
        if (! AppSettings::subscriptionsOn()) {
            return $query->where('status', ShopStatus::Active);
        }

        return $query->where('status', ShopStatus::Active)
            ->where(fn ($q) => $q->whereNull('subscription_ends_at')
                ->orWhere('subscription_ends_at', '>=', now()->subDays(static::graceDays())));
    }

    public function graceEndsAt(): ?Carbon
    {
        return $this->subscription_ends_at?->copy()->addDays(static::graceDays());
    }

    /** Approved, but its ads are hidden until it renews. */
    public function isLapsed(): bool
    {
        return AppSettings::subscriptionsOn()
            && $this->isActive() && $this->subscription_ends_at !== null && $this->graceEndsAt()->isPast();
    }

    /** Approved and showing: gets its page and the business badge on its ads. */
    public function isLive(): bool
    {
        return $this->isActive() && ! $this->isLapsed();
    }

    /**
     * Where the business is with its time:
     * active (more than 14 days left), ending (14 days or less), grace (ended, ads still up), lapsed (ads hidden).
     */
    public function subscriptionState(): ?string
    {
        if (! AppSettings::subscriptionsOn() || ! $this->isActive() || ! $this->subscription_ends_at) {
            return null;
        }

        return match (true) {
            $this->isLapsed() => 'lapsed',
            $this->subscription_ends_at->isPast() => 'grace',
            $this->subscription_ends_at->lte(now()->addDays(14)) => 'ending',
            default => 'active',
        };
    }

    /** What the business writes on its bank transfer, so we can match the payment. */
    public function paymentReference(): string
    {
        return 'RZB-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(ShopRenewal::class)->latest();
    }

    protected static function booted(): void
    {
        static::creating(function (Shop $shop) {
            if (! $shop->slug) {
                $base = Str::slug($shop->name) ?: 'shop';
                // Paths the website already uses under /shops.
                if (in_array($base, ['open', 'new', 'edit'], true)) {
                    $base .= '-shop';
                }
                $slug = $base;
                $i = 2;
                while (static::withTrashed()->where('slug', $slug)->exists()) {
                    $slug = "{$base}-{$i}";
                    $i++;
                }
                $shop->slug = $slug;
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(ShopChange::class);
    }

    /** Changes waiting for staff (at most one set at a time). */
    public function pendingChange(): HasOne
    {
        return $this->hasOne(ShopChange::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('status', ShopChange::PENDING));
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ShopPhoto::class)->orderBy('sort_order');
    }

    /** The business websites (name.rezlify.com), oldest first. A business may have up to PublishingAccess::SITE_LIMIT. */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class)->orderBy('created_at')->orderBy('id');
    }

    /** Its first (oldest) website. */
    public function site(): HasOne
    {
        return $this->hasOne(Site::class)->oldestOfMany();
    }

    /** Its lawyer listing, if the owner is a lawyer. */
    public function lawyer(): HasOne
    {
        return $this->hasOne(LawyerProfile::class);
    }

    /** Its best work, in the order the owner chose. */
    public function portfolio(): HasMany
    {
        return $this->hasMany(PortfolioProject::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Its feed posts. */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function coverPhoto(): HasOne
    {
        return $this->hasOne(ShopPhoto::class)->where('is_cover', true);
    }

    public function isActive(): bool
    {
        return $this->status === ShopStatus::Active;
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->ofMany(
            ['ends_at' => 'max'],
            fn ($query) => $query
                ->where('status', SubscriptionStatus::Active)
                ->where('ends_at', '>', now()),
        );
    }

    public function isSubscribed(): bool
    {
        return $this->activeSubscription !== null;
    }

    public function isBusinessVerified(): bool
    {
        return $this->business_verified_at !== null;
    }
}
