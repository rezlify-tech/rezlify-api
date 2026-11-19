<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money sent to the artisan when a paid job completes. Amount in kobo. */
class BookingPayout extends Model
{
    public const PROCESSING = 'processing';

    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    protected $fillable = ['booking_id', 'user_id', 'payout_account_id', 'amount', 'provider_reference', 'status', 'failure_reason', 'sent_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'sent_at' => 'datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
