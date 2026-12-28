<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One payment to post a property ad. amount and fees are in kobo. */
class PropertyFeePayment extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'amount' => 'integer', 'fees' => 'integer'];
    }
}
