<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money sent to a business for a website order the customer paid online. Amount in kobo. */
class SiteOrderPayout extends Model
{
    public const PROCESSING = 'processing';

    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    protected $fillable = ['site_order_id', 'user_id', 'payout_account_id', 'amount', 'provider_reference', 'status', 'failure_reason', 'sent_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'sent_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SiteOrder::class, 'site_order_id');
    }
}
