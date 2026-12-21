<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One visit to a page on rezlify.com or studio.rezlify.com. No IP address is kept: only a random id from the visitor's own browser. */
class PageView extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime'];
    }
}
