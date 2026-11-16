<?php

namespace App\Models;

use App\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * We never store the raw NIN/BVN: only the last 4 digits, a one-way fingerprint (to stop
 * reuse across accounts), the names on record and the provider's reference.
 */
class IdentityVerification extends Model
{
    protected $fillable = [
        'user_id',
        'type',
        'provider',
        'provider_reference',
        'id_last4',
        'id_hash',
        'name_on_record',
        'first_name',
        'middle_name',
        'last_name',
        'selfie_score',
        'liveness_score',
        'status',
        'rejection_reason',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => VerificationStatus::class,
            'verified_at' => 'datetime',
            'selfie_score' => 'float',
            'liveness_score' => 'float',
        ];
    }

    /** Fingerprint of a BVN/NIN: the same number always gives the same hash, but it can't be reversed. */
    public static function fingerprint(string $type, string $number): string
    {
        return hash_hmac('sha256', $type.':'.$number, (string) config('app.key'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
