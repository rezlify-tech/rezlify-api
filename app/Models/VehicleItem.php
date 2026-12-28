<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One make, model, part group or part that sellers can pick. Staff change these in the admin. */
class VehicleItem extends Model
{
    public const LISTS = ['car', 'motorcycle', 'keke', 'bus', 'truck', 'machine', 'part'];

    protected $fillable = ['list', 'parent_id', 'name', 'sort'];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }
}
