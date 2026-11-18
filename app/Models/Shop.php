<?php

namespace App\Models;

use App\Enums\ShopStatus;
use App\Enums\SubscriptionStatus;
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
    ];

    protected function casts(): array
    {
        return [
            'business_verified_at' => 'datetime',
            'status' => ShopStatus::class,
            'categories' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'cac_verified_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
        ];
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

    public function photos(): HasMany
    {
        return $this->hasMany(ShopPhoto::class)->orderBy('sort_order');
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
