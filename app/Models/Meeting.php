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

    /** Started now, made for later (a link for any time), or scheduled for a date and time. */
    public const INSTANT = 'instant';

    public const LATER = 'later';

    public const SCHEDULED = 'scheduled';

    /** A "for later" link works this long. */
    public const LATER_DAYS = 30;

    /** A scheduled meeting can still be used this long after its time. */
    public const SCHEDULED_GRACE_HOURS = 24;

    /** Meetings made ahead that one person can have waiting. */
    public const MAX_PLANNED = 20;

    protected $fillable = ['title', 'booking_id', 'max_people', 'minutes', 'kind', 'scheduled_for'];

    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'day_reminded_at' => 'datetime',
            'soon_reminded_at' => 'datetime',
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
            $m->kind ??= self::INSTANT;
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

    /** The link to share and put in emails, e.g. https://meet.rezlify.com/ABCDEFGH23 */
    public function url(): string
    {
        $base = config('rezlify.meet_url') ?: config('rezlify.web_url').'/meet';

        return "{$base}/{$this->code}";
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

        return now()->lt($this->usableUntil());
    }

    /** Until when a meeting nobody has joined yet can still be used. */
    public function usableUntil(): \Illuminate\Support\Carbon
    {
        return match ($this->kind) {
            self::LATER => $this->created_at->copy()->addDays(self::LATER_DAYS),
            self::SCHEDULED => ($this->scheduled_for ?? $this->created_at)->copy()->addHours(self::SCHEDULED_GRACE_HOURS),
            default => $this->created_at->copy()->addMinutes(self::WAIT_MINUTES),
        };
    }

    /** Open meetings whose time is up, or that nobody joined in time. */
    public function scopeDue(Builder $q): Builder
    {
        return $q->where('status', self::OPEN)->where(fn ($w) => $w
            ->where('ends_at', '<=', now())
            ->orWhere(fn ($x) => $x->whereNull('ends_at')->where(fn ($k) => $k
                ->where(fn ($i) => $i->where('kind', self::INSTANT)->where('created_at', '<=', now()->subMinutes(self::WAIT_MINUTES)))
                ->orWhere(fn ($l) => $l->where('kind', self::LATER)->where('created_at', '<=', now()->subDays(self::LATER_DAYS)))
                ->orWhere(fn ($sc) => $sc->where('kind', self::SCHEDULED)->where('scheduled_for', '<=', now()->subHours(self::SCHEDULED_GRACE_HOURS))))));
    }

    /** The least time left that's worth starting a meeting with. */
    public const MIN_MINUTES = 2;

    /**
     * Seconds of meeting this host has used today (Lagos time): from when someone joined until
     * it ended, or until now for one still running.
     */
    public static function secondsUsedToday(string $hostId, ?string $except = null): int
    {
        $start = now('Africa/Lagos')->startOfDay()->utc();

        return (int) static::where('host_id', $hostId)
            ->where('counted_at', '>=', $start)
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->get()
            ->sum(function (Meeting $m) {
                $until = collect([$m->ended_at ?? now(), $m->ends_at ?? now()])->min();

                return max(0, $m->counted_at->diffInSeconds($until, false));
            });
    }

    /** Whole minutes of meeting time this host has left today. */
    public static function minutesLeftToday(string $hostId, ?string $except = null): int
    {
        $allowed = (int) \App\Support\AppSettings::get('meeting_minutes') * 60;

        return intdiv(max(0, $allowed - static::secondsUsedToday($hostId, $except)), 60);
    }
}
