<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request a customer sent from a business website's request form. */
class SiteLead extends Model
{
    public const STATUSES = ['new', 'contacted', 'won', 'lost', 'spam'];

    protected $fillable = ['service', 'name', 'phone', 'area', 'details'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'status_changed_at' => 'datetime'];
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
