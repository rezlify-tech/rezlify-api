<?php

namespace App\Models;

use App\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** We never store the raw NIN/BVN, only the provider reference and last 4 digits. */
class IdentityVerification extends Model
{
    protected $fillable = [
        'user_id',
        'type',
        'provider',
        'provider_reference',
        'id_last4',
        'name_on_record',
        'status',
        'rejection_reason',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => VerificationStatus::class,
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
