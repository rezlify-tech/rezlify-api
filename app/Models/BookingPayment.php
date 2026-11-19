<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money a customer pays for a booking (a one-time account they transfer into). Amounts in kobo. */
class BookingPayment extends Model
{
    public const PENDING = 'pending';

    public const SUCCESSFUL = 'successful';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'booking_id', 'provider', 'provider_reference', 'account_number', 'bank_name', 'account_name',
        'amount', 'status', 'expires_at', 'paid_at', 'payload', 'refund_reference',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function isUsable(): bool
    {
        return $this->status === self::PENDING && $this->expires_at?->isFuture();
    }
}
