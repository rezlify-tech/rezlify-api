<?php

namespace App\Models;

use App\Support\AppSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone buying a ticket. Amounts are kobo. */
class EventOrder extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const EXPIRED = 'expired';

    public const REFUND_DUE = 'refund_due';

    public const REFUNDED = 'refunded';

    /** How long a seat is kept while someone is paying. */
    public const HOLD_MINUTES = 30;

    protected $fillable = [
        'event_page_id', 'event_ticket_type_id', 'event_registration_id', 'event_payout_id', 'name', 'email', 'phone', 'answers', 'wants_updates',
        'reference', 'quantity', 'people', 'amount', 'provider_fee', 'rezlify_fee', 'organiser_amount', 'status', 'paid_at', 'release_at', 'refunded_at',
        'refund_days', 'refund_requested_at', 'refund_reason', 'refund_declined_at', 'refund_amount',
    ];

    protected function casts(): array
    {
        return [
            'answers' => 'array', 'people' => 'array', 'quantity' => 'integer', 'wants_updates' => 'boolean', 'amount' => 'integer', 'provider_fee' => 'integer', 'rezlify_fee' => 'integer',
            'organiser_amount' => 'integer', 'paid_at' => 'datetime', 'release_at' => 'datetime', 'refunded_at' => 'datetime',
            'refund_days' => 'integer', 'refund_requested_at' => 'datetime', 'refund_declined_at' => 'datetime', 'refund_amount' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(EventPage::class, 'event_page_id');
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(EventPayout::class, 'event_payout_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'event_registration_id');
    }

    /** The last moment the buyer may ask for money back. Empty when they were never offered it. */
    public function refundDeadline(EventPage $event): ?CarbonInterface
    {
        if ($this->refund_days === null || ! $this->paid_at) {
            return null;
        }

        return $event->kind === 'event' && $event->starts_at
            ? $event->starts_at->copy()->subDays($this->refund_days)
            : $this->paid_at->copy()->addDays($this->refund_days);
    }

    public function refundOpen(EventPage $event): bool
    {
        return $this->refundDeadline($event)?->isFuture() ?? false;
    }

    /** Seats people are paying for right now. */
    public static function held(string $eventId, ?int $ticketId = null): int
    {
        return (int) self::query()->where('event_page_id', $eventId)->where('status', self::PENDING)
            ->where('created_at', '>', now()->subMinutes(self::HOLD_MINUTES))
            ->when($ticketId !== null, fn ($q) => $q->where('event_ticket_type_id', $ticketId))
            ->sum('quantity');
    }

    /**
     * Who gets what from one ticket, using the admin's settings as they are when the buyer pays.
     *
     * @return array{rezlify_fee: int, provider_fee: int, organiser_amount: int}
     */
    public static function split(int $price, int $providerFee): array
    {
        $rezlify = (int) round($price * (float) AppSettings::get('event_ticket_fee_percent') / 100);
        $organiserPays = AppSettings::get('event_ticket_fee_payer') === 'owner' ? $providerFee : 0;

        return ['rezlify_fee' => $rezlify, 'provider_fee' => $providerFee, 'organiser_amount' => max(0, $price - $rezlify - $organiserPays)];
    }
}
