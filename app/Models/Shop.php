<?php

namespace App\Models;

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
    ];

    protected function casts(): array
    {
        return [
            'business_verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Shop $shop) {
            if (! $shop->slug) {
                $base = Str::slug($shop->name);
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
