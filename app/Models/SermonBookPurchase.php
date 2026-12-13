<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One payment to publish a sermon book. amount and fees are in kobo. */
class SermonBookPurchase extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected $table = 'sermon_book_purchases';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'amount' => 'integer', 'fees' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(SermonBook::class, 'sermon_book_id');
    }
}
