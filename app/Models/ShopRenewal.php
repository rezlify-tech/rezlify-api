<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One renewal of a business account: asked for by the business ("I've paid") and confirmed or declined by an admin. */
class ShopRenewal extends Model
{
    public const REQUESTED = 'requested';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    protected $fillable = ['shop_id', 'status', 'amount_naira', 'months', 'payer_name', 'note', 'period_ends_at', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return [
            'amount_naira' => 'integer',
            'months' => 'integer',
            'period_ends_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
