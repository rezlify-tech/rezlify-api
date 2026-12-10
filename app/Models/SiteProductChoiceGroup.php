<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One question on an item ("Protein", "Extras"): required or optional, one pick or many. */
class SiteProductChoiceGroup extends Model
{
    protected $fillable = ['name', 'required', 'multiple', 'min_picks', 'max_picks', 'position'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'multiple' => 'boolean', 'min_picks' => 'integer', 'max_picks' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(SiteProduct::class, 'site_product_id');
    }

    public function choices(): HasMany
    {
        return $this->hasMany(SiteProductChoice::class)->orderBy('position');
    }

    /** The fewest picks the customer must make. */
    public function least(): int
    {
        return $this->required ? max(1, (int) $this->min_picks) : (int) $this->min_picks;
    }

    /** The most picks allowed; one for a single-pick group, null for no limit. */
    public function most(): ?int
    {
        return $this->multiple ? $this->max_picks : 1;
    }
}
