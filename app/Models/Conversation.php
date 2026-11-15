<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Conversation extends Model
{
    protected $fillable = ['listing_id', 'buyer_id', 'seller_id', 'last_message_at', 'buyer_read_at', 'seller_read_at'];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'buyer_read_at' => 'datetime',
            'seller_read_at' => 'datetime',
        ];
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    /** Conversations the user is part of, newest activity first. */
    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->where('buyer_id', $user->getKey())->orWhere('seller_id', $user->getKey()))
            ->orderByDesc('last_message_at');
    }

    public function isParticipant(User $user): bool
    {
        return in_array($user->getKey(), [$this->buyer_id, $this->seller_id], true);
    }

    public function otherParticipantId(User $user): string
    {
        return $this->buyer_id === $user->getKey() ? $this->seller_id : $this->buyer_id;
    }

    public function hasUnreadFor(User $user): bool
    {
        $readAt = $this->buyer_id === $user->getKey() ? $this->buyer_read_at : $this->seller_read_at;

        return $this->last_message_at !== null && ($readAt === null || $readAt->lt($this->last_message_at));
    }

    public function markReadBy(User $user): void
    {
        $column = $this->buyer_id === $user->getKey() ? 'buyer_read_at' : 'seller_read_at';
        $this->forceFill([$column => now()])->save();
    }
}
