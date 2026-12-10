<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Conversation extends Model
{
    protected $fillable = ['listing_id', 'post_id', 'site_id', 'booking_id', 'buyer_id', 'seller_id', 'last_message_at', 'buyer_read_at', 'seller_read_at'];

    /** Defaults for a new conversation, so they're right before the first save. */
    protected $attributes = [
        'last_message_id' => null,
        'buyer_last_read_id' => null,
        'seller_last_read_id' => null,
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'buyer_read_at' => 'datetime',
            'seller_read_at' => 'datetime',
            'last_message_id' => 'integer',
            'buyer_last_read_id' => 'integer',
            'seller_last_read_id' => 'integer',
        ];
    }

    /** The feed post it's about, when it started from the feed instead of an ad. */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /** The business website it's about, when a visitor started it from a website. */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * The booking it's about: a project chat between the customer (buyer_id) and the
     * artisan or professional (seller_id), where they agree the job before paying.
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id')->withTrashed();
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id')->withTrashed();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at');
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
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
        $readId = $this->buyer_id === $user->getKey() ? $this->buyer_last_read_id : $this->seller_last_read_id;

        return $this->last_message_id !== null && ($readId === null || $readId < $this->last_message_id);
    }

    /** The other person has read up to this message (for "Seen"). */
    public function lastReadIdOf(string $userId): ?int
    {
        return $this->buyer_id === $userId ? $this->buyer_last_read_id : $this->seller_last_read_id;
    }

    /**
     * Mark everything up to the latest message as read by this user.
     * Returns true when that changed anything (so we only announce real changes).
     */
    public function markReadBy(User $user): bool
    {
        $isBuyer = $this->buyer_id === $user->getKey();
        $column = $isBuyer ? 'buyer_last_read_id' : 'seller_last_read_id';
        $latest = $this->last_message_id ?? $this->messages()->getQuery()->reorder()->max('id');
        $latest = $latest === null ? null : (int) $latest;
        $changed = $latest !== null && $this->{$column} !== $latest;

        $this->forceFill([
            $isBuyer ? 'buyer_read_at' : 'seller_read_at' => now(),
            $column => $latest,
        ])->save();

        return $changed;
    }
}
