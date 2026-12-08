<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SiteProductOption extends Model
{
    public const KINDS = ['size', 'colour', 'text'];

    protected $fillable = ['name', 'kind', 'position'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(SiteProduct::class, 'site_product_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(SiteProductOptionValue::class)->orderBy('position');
    }
}
