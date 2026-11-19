<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $fillable = ['parent_id', 'name', 'slug', 'icon', 'conditions', 'sort_order', 'is_active', 'is_perishable'];

    /** The standard conditions, used when a category doesn't set its own. */
    public const DEFAULT_CONDITIONS = [
        'brand_new' => 'Brand new',
        'foreign_used' => 'Foreign used',
        'nigerian_used' => 'Nigerian used',
        'refurbished' => 'Refurbished',
        'faulty' => 'Faulty / for parts',
    ];

    /** @return array<string, string> condition => label, for this category */
    public function conditionOptions(): array
    {
        return $this->conditions ?: self::DEFAULT_CONDITIONS;
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            // Fresh and frozen food: a shorter Buy now window to report a problem.
            'is_perishable' => 'boolean',
            'conditions' => 'array',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('sort_order');
    }

    /** The extra fields sellers fill for this category (named "fields" to avoid clashing with Eloquent). */
    public function fields(): HasMany
    {
        return $this->hasMany(CategoryAttribute::class)->orderBy('sort_order');
    }

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeRoots(Builder $query): Builder
    {
        return $query->whereNull('parent_id')->orderBy('sort_order');
    }
}
