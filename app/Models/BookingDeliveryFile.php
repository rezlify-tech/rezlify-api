<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file in a delivery. Uploaded straight to the API first (booking_delivery_id null), then
 * attached when the provider hands over. Kept on the private disk; only the two sides can download it.
 */
class BookingDeliveryFile extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['path', 'name', 'size', 'mime'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /** Uploads not attached to a delivery within this long are deleted. */
    public const UNATTACHED_HOURS = 24;

    /** Uploads waiting to be handed over, per booking. */
    public const MAX_WAITING = 20;

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(BookingDelivery::class, 'booking_delivery_id');
    }
}
