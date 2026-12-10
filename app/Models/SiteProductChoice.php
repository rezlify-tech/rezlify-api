<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One answer in a group, with the price it adds (or takes off) and a sold-out switch. */
class SiteProductChoice extends Model
{
    protected $fillable = ['name', 'price_delta', 'is_available', 'is_default', 'position'];

    protected function casts(): array
    {
        return ['price_delta' => 'integer', 'is_available' => 'boolean', 'is_default' => 'boolean'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(SiteProductChoiceGroup::class, 'site_product_choice_group_id');
    }
}
