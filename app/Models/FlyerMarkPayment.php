<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One payment to take the Rezlify mark off an event's attending pictures. amount and fees are in kobo. */
class FlyerMarkPayment extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'amount' => 'integer', 'fees' => 'integer'];
    }
}
