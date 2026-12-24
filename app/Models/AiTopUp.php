<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One payment for extra AI tries. amount and fees are in kobo. */
class AiTopUp extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'expires_at' => 'datetime', 'uses' => 'integer', 'used' => 'integer', 'amount' => 'integer', 'fees' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
