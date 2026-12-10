<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteOrderItem extends Model
{
    protected $fillable = ['site_product_id', 'site_product_variant_id', 'name', 'variant_label', 'unit', 'quantity', 'unit_price', 'line_total', 'choices', 'note'];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_price' => 'integer', 'line_total' => 'integer', 'choices' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SiteOrder::class, 'site_order_id');
    }
}
