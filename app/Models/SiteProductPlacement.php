<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/** One product on one website. */
class SiteProductPlacement extends Pivot
{
    protected $table = 'site_product_placements';

    public $incrementing = false;

    public $timestamps = false;

    /** A product put on a website belongs to that website's owner, whoever made it. */
    protected static function booted(): void
    {
        static::created(function (self $placement) {
            SiteProduct::query()->whereKey($placement->site_product_id)->whereNull('user_id')
                ->update(['user_id' => Site::query()->whereKey($placement->site_id)->value('user_id')]);
        });
    }
}
