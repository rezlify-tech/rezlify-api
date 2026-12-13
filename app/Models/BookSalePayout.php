<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money sent to an author for a book a reader bought. Amount in kobo. */
class BookSalePayout extends Model
{
    public const PROCESSING = 'processing';

    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    protected $fillable = ['book_sale_id', 'user_id', 'payout_account_id', 'amount', 'provider_reference', 'status', 'failure_reason', 'sent_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'sent_at' => 'datetime'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(BookSale::class, 'book_sale_id');
    }
}
