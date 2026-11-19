<?php

namespace App\Models;

use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A public comment under a feed post. */
class PostComment extends Model
{
    protected $fillable = ['body'];

    protected $attributes = ['hidden_at' => null, 'hidden_reason' => null];

    protected function casts(): array
    {
        return ['hidden_at' => 'datetime'];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Showing: not taken down, and its author isn't suspended. */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at')->whereHas('user', fn ($q) => $q->where('status', '!=', UserStatus::Suspended->value));
    }
}
