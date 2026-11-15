<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum OrderStatus: string
{
    use HasLabel;

    case PendingPayment = 'pending_payment';
    case Paid = 'paid';                 // money held in escrow
    case HandedOver = 'handed_over';    // seller says delivered, auto-release timer running
    case Confirmed = 'confirmed';       // buyer happy (or timer ran out)
    case Released = 'released';         // money paid out to seller
    case Disputed = 'disputed';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    /** @return array<int, self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::PendingPayment => [self::Paid, self::Cancelled],
            self::Paid => [self::HandedOver, self::Disputed, self::Refunded],
            self::HandedOver => [self::Confirmed, self::Disputed],
            self::Confirmed => [self::Released],
            self::Disputed => [self::Released, self::Refunded],
            self::Released, self::Cancelled, self::Refunded => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /** The orders column stamped when an order enters this status. */
    public function timestampColumn(): ?string
    {
        return match ($this) {
            self::Paid => 'paid_at',
            self::HandedOver => 'handed_over_at',
            self::Confirmed => 'confirmed_at',
            self::Released => 'released_at',
            self::Cancelled => 'cancelled_at',
            self::Refunded => 'refunded_at',
            default => null,
        };
    }

    public function isFinal(): bool
    {
        return $this->allowedNext() === [];
    }

    /** Money is sitting in escrow. */
    public function holdsFunds(): bool
    {
        return in_array($this, [self::Paid, self::HandedOver, self::Confirmed, self::Disputed], true);
    }
}
