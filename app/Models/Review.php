<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rating from someone who paid: after a completed Buy now order (order_id) or a completed
 * artisan booking (booking_id + shop_id). Both count towards the reviewee's rating.
 */
class Review extends Model
{
    protected $fillable = ['order_id', 'booking_id', 'shop_id', 'reviewer_id', 'reviewee_id', 'rating', 'comment'];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'replied_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Keep the seller's cached rating in sync.
        static::saved(fn (Review $review) => $review->reviewee?->refreshRating());
        static::deleted(fn (Review $review) => $review->reviewee?->refreshRating());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Set for reviews of an artisan's work (booking reviews). */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ReviewPhoto::class)->orderBy('sort_order');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id')->withTrashed();
    }

    public function reviewee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewee_id')->withTrashed();
    }

    public function reply(string $text): void
    {
        $this->forceFill(['seller_reply' => $text, 'replied_at' => now()])->save();
    }
}
