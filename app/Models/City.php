<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A town or area people choose for ads, profiles and businesses (Akure, Ikeja, Wuse…).
 * Rankings run per town, per state and for all of Nigeria. Latitude/longitude is the
 * town's centre when we know it (for "near you" later); some areas don't have one yet.
 */
class City extends Model
{
    public $timestamps = false;

    protected $fillable = ['state_id', 'name', 'slug', 'latitude', 'longitude'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }
}
