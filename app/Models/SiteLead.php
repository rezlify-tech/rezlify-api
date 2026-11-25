<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request a customer sent from a business website's request form. */
class SiteLead extends Model
{
    public const STATUSES = ['new', 'contacted', 'won', 'lost', 'spam'];

    /** Photos a customer can add to a request. */
    public const MAX_PHOTOS = 3;

    protected $fillable = ['service', 'trade', 'answers', 'photos', 'name', 'phone', 'area', 'details', 'items', 'estimate', 'estimate_partial', 'handover', 'wanted_on'];

    /** How the job reaches the business, in words. */
    public const HANDOVER_LABELS = ['pickup' => 'Pick up from me', 'dropoff' => "I'll drop it off", 'home' => 'Come to me'];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'items' => 'array',
            'answers' => 'array',
            'photos' => 'array',
            'estimate' => 'integer',
            'estimate_partial' => 'boolean',
            'wanted_on' => 'date',
        ];
    }

    /** "5 × Shirt (Wash & iron)", one per line. */
    public function itemLines(): array
    {
        return array_map(
            fn ($i) => $i['qty'].' × '.$i['name'].($i['group'] ? " ({$i['group']})" : ''),
            $this->items ?? [],
        );
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
