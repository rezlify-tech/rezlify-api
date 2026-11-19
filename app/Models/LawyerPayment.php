<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One listing payment from a lawyer: "I've paid", then confirmed or declined by our team. */
class LawyerPayment extends Model
{
    public const REQUESTED = 'requested';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    protected $fillable = ['status', 'amount_naira', 'months', 'payer_name', 'note', 'period_ends_on'];

    protected function casts(): array
    {
        return ['amount_naira' => 'integer', 'months' => 'integer', 'period_ends_on' => 'date', 'decided_at' => 'datetime'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(LawyerProfile::class, 'lawyer_profile_id');
    }
}
