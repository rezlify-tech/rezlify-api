<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteBasketItem extends Model
{
    protected $fillable = ['site_product_id', 'site_product_variant_id', 'quantity', 'choices', 'note'];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'choices' => 'array'];
    }

    public function basket(): BelongsTo
    {
        return $this->belongsTo(SiteBasket::class, 'site_basket_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(SiteProduct::class, 'site_product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(SiteProductVariant::class, 'site_product_variant_id');
    }
}
