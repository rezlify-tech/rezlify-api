<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One webpage subscription payment: "I've paid", then confirmed or declined by our team. */
class SitePayment extends Model
{
    public const REQUESTED = 'requested';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    protected $fillable = ['status', 'amount_naira', 'months', 'payer_name', 'note', 'period_ends_on'];

    protected function casts(): array
    {
        return ['amount_naira' => 'integer', 'months' => 'integer', 'period_ends_on' => 'date', 'decided_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
