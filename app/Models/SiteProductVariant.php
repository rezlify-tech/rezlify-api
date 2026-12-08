<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteProductVariant extends Model
{
    protected $fillable = ['combination', 'value_ids', 'sku', 'price', 'stock', 'is_visible'];

    protected function casts(): array
    {
        return ['value_ids' => 'array', 'price' => 'integer', 'stock' => 'float', 'is_visible' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(SiteProduct::class, 'site_product_id');
    }

    /** "Medium / Black", for baskets and orders. */
    public function label(): string
    {
        $labels = SiteProductOptionValue::whereIn('id', $this->value_ids)->pluck('label', 'id');

        return collect($this->value_ids)->map(fn ($id) => $labels[$id] ?? '')->filter()->implode(' / ');
    }
}
