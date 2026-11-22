<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A video meeting.
 *   open (waiting)  started, nobody else has joined yet; closes unused after WAIT_MINUTES
 *   open (live)     someone else joined: counted against the host's daily limit, clock running
 *   ended           by the host, by time, or unused
 */
class Meeting extends Model
{
    use HasUlids;

    public const OPEN = 'open';

    public const ENDED = 'ended';

    /** A meeting nobody joins closes after this, without counting. */
    public const WAIT_MINUTES = 30;

    protected $fillable = ['title', 'booking_id', 'max_people', 'minutes'];

    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
            'ends_at' => 'datetime',
            'ended_at' => 'datetime',
            'max_people' => 'integer',
            'minutes' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Meeting $m) {
            $m->code ??= static::newCode();
            $m->status ??= self::OPEN;
        });
    }

    /** Easy to read out: no 0/O or 1/l. */
    public static function newCode(): string
    {
        do {
            $code = collect(str_split(Str::upper(Str::random(40))))
                ->filter(fn ($c) => str_contains('ABCDEFGHJKMNPQRSTUVWXYZ23456789', $c))
                ->take(10)
                ->implode('');
        } while (strlen($code) < 10 || static::where('code', $code)->exists());

        return $code;
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MeetingParticipant::class)->orderBy('joined_at');
    }

    /** People in the meeting right now. */
    public function present(): HasMany
    {
        return $this->participants()->whereNull('left_at');
    }

    /** Still running: not ended, not past its time, and (while waiting) not abandoned. */
    public function isLive(): bool
    {
        if ($this->status !== self::OPEN) {
            return false;
        }
        if ($this->ends_at) {
            return $this->ends_at->isFuture();
        }

        return $this->created_at->gt(now()->subMinutes(self::WAIT_MINUTES));
    }

    /** Open meetings whose time is up, or that nobody joined in time. */
    public function scopeDue(Builder $q): Builder
    {
        return $q->where('status', self::OPEN)->where(fn ($w) => $w
            ->where('ends_at', '<=', now())
            ->orWhere(fn ($x) => $x->whereNull('ends_at')->where('created_at', '<=', now()->subMinutes(self::WAIT_MINUTES))));
    }

    /** Starts that count today (Lagos time) for this host. */
    public static function countedToday(string $hostId): int
    {
        $start = now('Africa/Lagos')->startOfDay()->utc();

        return static::where('host_id', $hostId)->where('counted_at', '>=', $start)->count();
    }
}
