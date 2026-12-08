<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteProductOptionValue extends Model
{
    protected $fillable = ['label', 'swatch', 'position'];

    public function option(): BelongsTo
    {
        return $this->belongsTo(SiteProductOption::class, 'site_product_option_id');
    }
}
