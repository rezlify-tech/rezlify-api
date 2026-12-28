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

    /** A size sold on a website shows on the product and its marketplace ad. */
    protected static function booted(): void
    {
        static::saved(function (self $variant) {
            if (! $variant->wasRecentlyCreated && $variant->wasChanged(['stock', 'is_visible'])) {
                \App\Services\Listings\ProductMarket::stockChanged($variant->product()->firstOrFail());
            }
        });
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
