<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One payment to put one or more websites live for a set time. amount and fees are in kobo. */
class SitePublishPayment extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['site_ids' => 'array', 'paid_at' => 'datetime', 'months' => 'integer', 'amount' => 'integer', 'fees' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
