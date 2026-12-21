<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MailCampaign extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'blocks' => 'array',
            'send_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(MailRecipient::class, 'campaign_id');
    }

    /** Only drafts and scheduled campaigns can still be changed. */
    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'scheduled'], true);
    }

    /** @return array{total: int, sent: int, failed: int, queued: int, skipped: int} */
    public function counts(): array
    {
        $by = $this->recipients()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'total' => (int) $by->sum(),
            'sent' => (int) ($by['sent'] ?? 0),
            'failed' => (int) ($by['failed'] ?? 0),
            'queued' => (int) ($by['queued'] ?? 0),
            'skipped' => (int) ($by['skipped'] ?? 0),
        ];
    }
}
