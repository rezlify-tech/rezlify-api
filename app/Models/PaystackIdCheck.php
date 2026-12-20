<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A BVN and bank account check that Paystack is validating. We never keep the BVN: only its last 4 digits and a one-way fingerprint. */
class PaystackIdCheck extends Model
{
    public const CHECKING = 'checking';

    public const PASSED = 'passed';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected $hidden = ['selfie_path', 'id_hash', 'account_number'];

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'settled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
