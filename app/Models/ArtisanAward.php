<?php

namespace App\Models;

use App\Support\Trades;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A No. 1 for a trade in a town, state or Nigeria, for a month or year. See App\Services\Artisans\Awards. */
class ArtisanAward extends Model
{
    public const WAITING = 'waiting';

    public const SENT = 'sent';

    public const SKIPPED = 'skipped';

    protected $fillable = ['shop_id', 'trade', 'level', 'place_key', 'place_name', 'period_kind', 'period', 'rank', 'stars'];

    protected function casts(): array
    {
        return ['rank' => 'integer', 'stars' => 'integer', 'gift_at' => 'datetime'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function giftBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gift_by');
    }

    public function tradeName(): string
    {
        return Trades::find($this->trade)['name'] ?? ucfirst($this->trade);
    }

    /** "November 2026" or "2026" */
    public function periodLabel(): string
    {
        return $this->period_kind === 'month'
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->period.'-01', 'Africa/Lagos')->format('F Y')
            : $this->period;
    }

    /** "Top barber in Akure · November 2026", "Barber of the year in Nigeria · 2026" */
    public function title(): string
    {
        $trade = strtolower($this->tradeName());

        return $this->period_kind === 'year'
            ? ucfirst($trade)." of the year in {$this->place_name} · {$this->period}"
            : "Top {$trade} in {$this->place_name} · {$this->periodLabel()}";
    }
}
