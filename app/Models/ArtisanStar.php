<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One star: a paid job the customer was happy with. See App\Services\Artisans\Rankings. */
class ArtisanStar extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'booking_id', 'customer_id', 'trade', 'month', 'year'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'created_at' => 'datetime'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
