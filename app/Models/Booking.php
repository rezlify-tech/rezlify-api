<?php

namespace App\Models;

use App\Support\Trades;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer asking an artisan to do a job. Step one of booking:
 *   requested → accepted | declined | cancelled (by the customer) | expired (no answer in time)
 * Quotes, payment held by Rezlify and "job done" build on accepted bookings next.
 */
class Booking extends Model
{
    use HasUlids;

    public const REQUESTED = 'requested';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    /** Statuses still waiting on someone. */
    public const OPEN = [self::REQUESTED, self::ACCEPTED];

    /** How long an artisan has to answer a request. */
    public const ANSWER_WITHIN_HOURS = 48;

    /** How many open requests one customer can have with one artisan. */
    public const MAX_OPEN_PER_ARTISAN = 3;

    protected $fillable = [
        'customer_id', 'shop_id', 'trade', 'mode', 'details', 'note', 'when_type', 'wanted_at',
        'address', 'landmark', 'city_id', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'wanted_at' => 'datetime',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Booking $booking) {
            $booking->reference ??= static::generateReference();
            $booking->status ??= self::REQUESTED;
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class)->withTrashed();
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(BookingPhoto::class)->orderBy('sort_order');
    }

    /** Requests nobody answered in time. */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where('status', self::REQUESTED)->where('expires_at', '<', now());
    }

    public function tradeName(): string
    {
        return Trades::find($this->trade)['name'] ?? $this->trade;
    }

    /** Readable, unambiguous reference, e.g. RZK-7KQ2M9 (no 0/O/1/I). */
    public static function generateReference(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $reference = "RZK-{$code}";
        } while (static::where('reference', $reference)->exists());

        return $reference;
    }
}
