<?php

namespace App\Models;

use App\Support\Trades;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ready-made offer at a fixed price, for online work: what's included, how many days, and how
 * many rounds of changes. Buying one makes a booking that's already quoted with these terms.
 */
class ServicePackage extends Model
{
    /** Per business. */
    public const MAX = 6;

    public const MAX_INCLUDES = 8;

    public const MAX_DAYS = 90;

    public const MAX_REVISIONS = 10;

    protected $fillable = ['trade', 'title', 'description', 'includes', 'price_naira', 'delivery_days', 'revisions', 'active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'includes' => 'array',
            'price_naira' => 'integer',
            'delivery_days' => 'integer',
            'revisions' => 'integer',
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function present(bool $owner = false): array
    {
        $trade = Trades::find($this->trade);

        return [
            'id' => $this->id,
            'trade' => ['slug' => $this->trade, 'name' => $trade['name'] ?? $this->trade, 'group' => $trade['group'] ?? null],
            'title' => $this->title,
            'description' => $this->description,
            'includes' => array_values($this->includes ?? []),
            'price' => $this->price_naira,
            'deliveryDays' => $this->delivery_days,
            'revisions' => $this->revisions,
            ...($owner ? ['active' => $this->active] : []),
        ];
    }
}
