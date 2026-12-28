<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A vehicle a part fits. */
class ListingFit extends Model
{
    public $timestamps = false;

    protected $fillable = ['make', 'model', 'year_from', 'year_to'];

    protected function casts(): array
    {
        return ['year_from' => 'integer', 'year_to' => 'integer'];
    }
}
