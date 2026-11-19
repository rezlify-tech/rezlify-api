<?php

namespace App\Models;

use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A feed post. Posted as a business page (shop_id set: work, new stock) or as a person
 * (a request, a question, anything else). Text, photos or both.
 */
class Post extends Model
{
    use HasUlids;

    protected $fillable = ['body', 'trade'];

    protected $attributes = ['shop_id' => null, 'trade' => null, 'photos_count' => 0, 'hidden_at' => null, 'hidden_reason' => null];

    protected function casts(): array
    {
        return ['photos_count' => 'integer', 'hidden_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(PostPhoto::class)->orderBy('sort_order');
    }

    /**
     * Showing in the feed: not taken down, its author isn't suspended, and a business
     * post's page is still live.
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at')
            ->whereHas('user', fn ($q) => $q->where('status', '!=', UserStatus::Suspended->value))
            ->where(fn ($q) => $q->whereNull('shop_id')->orWhereHas('shop', fn ($s) => $s->live()));
    }
}
