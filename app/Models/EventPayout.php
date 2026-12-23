<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money sent to an organiser for tickets sold. Amount in kobo. */
class EventPayout extends Model
{
    public const PROCESSING = 'processing';

    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    protected $fillable = ['event_page_id', 'user_id', 'payout_account_id', 'amount', 'provider_reference', 'status', 'failure_reason', 'sent_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'sent_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(EventPage::class, 'event_page_id');
    }

    public function organiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
