<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One piece of a business's best work, shown on its page. */
class PortfolioProject extends Model
{
    /** Most projects a business can show. */
    public const MAX = 10;

    /** Most photos on one project. */
    public const MAX_PHOTOS = 8;

    protected $fillable = ['title', 'description', 'trade', 'link', 'completed_on', 'sort_order'];

    protected $attributes = ['description' => null, 'trade' => null, 'link' => null, 'completed_on' => null, 'booking_id' => null, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['completed_on' => 'date', 'sort_order' => 'integer'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(PortfolioPhoto::class)->orderBy('sort_order');
    }
}
