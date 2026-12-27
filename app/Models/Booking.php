<?php

namespace App\Models;

use App\Support\Trades;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer booking an artisan for a job.
 *   requested → accepted | declined | cancelled (by the customer) | expired (no answer in time)
 *   (Accepted means "talking it through": the artisan opened the chat or replied in it.
 *    Sending a quote straight away moves a request to quoted.)
 *   accepted → quoted (invoice sent) → paid (Rezlify holds the money) → completed (artisan paid)
 *   paid → disputed (staff decide) → completed | refunded;  paid → refunded (artisan can't do it)
 * Amounts are in kobo. A completed booking counts towards the artisan's ranking.
 */
class Booking extends Model
{
    use HasUlids;

    public const REQUESTED = 'requested';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const QUOTED = 'quoted';

    public const PAID = 'paid';

    public const DISPUTED = 'disputed';

    public const COMPLETED = 'completed';

    public const REFUNDED = 'refunded';

    /** Statuses still in progress. */
    public const OPEN = [self::REQUESTED, self::ACCEPTED, self::QUOTED, self::PAID, self::DISPUTED];

    /** Agreed, not finished: shown as "upcoming" to the artisan. */
    public const ACTIVE = [self::ACCEPTED, self::QUOTED, self::PAID, self::DISPUTED];

    /** The customer can still cancel (nothing paid yet). */
    public const CANCELLABLE = [self::REQUESTED, self::ACCEPTED, self::QUOTED];

    /** How long an artisan has to answer a request. */
    public const ANSWER_WITHIN_HOURS = 48;

    /** Package orders not paid for within this many days are closed. */
    public const UNPAID_PACKAGE_DAYS = 7;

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
            'invoice_items' => 'array',
            'terms' => 'array',
            'due_on' => 'date',
            'terms_accepted_at' => 'datetime',
            'invoice_total' => 'integer',
            'fee_amount' => 'integer',
            'charge_amount' => 'integer',
            'artisan_amount' => 'integer',
            'processor_fee' => 'integer',
            'refunded_amount' => 'integer',
            'invoiced_at' => 'datetime',
            'paid_at' => 'datetime',
            'done_at' => 'datetime',
            'release_at' => 'datetime',
            'completed_at' => 'datetime',
            'refunded_at' => 'datetime',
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

    /** The package bought, when the booking came from one. */
    public function package(): BelongsTo
    {
        return $this->belongsTo(ServicePackage::class, 'service_package_id');
    }

    /** The project chat between the customer and the artisan, once one of them opens it. */
    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(BookingPhoto::class)->orderBy('sort_order');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BookingPayment::class);
    }

    public function payout(): HasOne
    {
        return $this->hasOne(BookingPayout::class);
    }

    /** The customer's review once the job is complete. */
    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /** Work handed over online, newest last. */
    public function deliveries(): HasMany
    {
        return $this->hasMany(BookingDelivery::class)->orderBy('number');
    }

    /** Rounds of changes the customer can ask for: the agreed number, or the default. */
    public function revisionsAllowed(): int
    {
        $agreed = $this->terms['revisions'] ?? null;

        return $agreed === null ? BookingDelivery::DEFAULT_REVISIONS : (int) $agreed;
    }

    public function dispute(): HasOne
    {
        return $this->hasOne(BookingDispute::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /** What the customer pays: the artisan's price plus any payment charge. */
    public function customerTotal(): int
    {
        return (int) $this->invoice_total + (int) $this->charge_amount;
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
