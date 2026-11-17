<?php

namespace App\Models;

use App\Enums\CallStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Call extends Model
{
    /** A call that rings longer than this counts as missed. */
    public const RING_SECONDS = 45;

    protected $fillable = ['conversation_id', 'caller_id', 'callee_id'];

    protected $attributes = [
        'status' => 'ringing',
        'duration_seconds' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => CallStatus::class,
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function caller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caller_id')->withTrashed();
    }

    public function callee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'callee_id')->withTrashed();
    }

    /** Calls still ringing or in progress (stale ringing ones excluded). */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('status', CallStatus::Active)
            ->orWhere(fn (Builder $r) => $r
                ->where('status', CallStatus::Ringing)
                ->where('created_at', '>=', now()->subSeconds(self::RING_SECONDS + 15))));
    }

    public function scopeInvolving(Builder $query, string $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('caller_id', $userId)->orWhere('callee_id', $userId));
    }

    public function isParticipant(User $user): bool
    {
        return in_array($user->getKey(), [$this->caller_id, $this->callee_id], true);
    }

    public function otherParticipantId(User $user): string
    {
        return $this->caller_id === $user->getKey() ? $this->callee_id : $this->caller_id;
    }
}
