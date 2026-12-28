<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One purchase (or free gift) of sponsored days. amount and fees are in kobo. */
class SponsorPayment extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'amount' => 'integer', 'fees' => 'integer', 'days' => 'integer'];
    }
}
