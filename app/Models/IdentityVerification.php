<?php

namespace App\Models;

use App\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Getting paid: a BVN check with a live selfie. The automatic checks run first (live person,
 * face matches the BVN photo, name on record); if they pass it waits (pending) for our team to
 * look at the selfie and approve.
 *
 * We never store the raw BVN: only the last 4 digits, a one-way fingerprint (to stop reuse across
 * accounts), the names on record and the provider's reference. The selfie is kept on the private
 * disk while it's reviewed, and deleted if it's turned down.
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

    /** Never in JSON: where the private selfie is kept. */
    protected $hidden = ['selfie_path', 'id_hash'];

    protected function casts(): array
    {
        return [
            'status' => VerificationStatus::class,
            'verified_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'selfie_score' => 'float',
            'liveness_score' => 'float',
        ];
    }

    /** Fingerprint of a BVN/NIN: the same number always gives the same hash, but it can't be reversed. */
    public static function fingerprint(string $type, string $number): string
    {
        return hash_hmac('sha256', $type.':'.$number, (string) config('app.key'));
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
