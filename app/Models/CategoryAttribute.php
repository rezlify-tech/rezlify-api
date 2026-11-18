<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CategoryAttribute extends Model
{
    protected $fillable = [
        'category_id',
        'key',
        'label',
        'type',
        'options',
        'show_when',
        'is_required',
        'is_filterable',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'show_when' => 'array',
            'is_required' => 'boolean',
            'is_filterable' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Is this detail part of the form, given the other answers?
     * show_when looks like {"type": ["Shoes"]}: shown only when Type is Shoes.
     */
    public function appliesTo(array $specs): bool
    {
        foreach ($this->show_when ?? [] as $key => $values) {
            if (! in_array((string) ($specs[$key] ?? ''), (array) $values, true)) {
                return false;
            }
        }

        return true;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
