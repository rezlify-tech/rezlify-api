<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopPhoto extends Model
{
    protected $fillable = ['shop_id', 'path', 'width', 'height', 'is_cover', 'is_storefront', 'sort_order'];

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'is_cover' => 'boolean',
            'is_storefront' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function url(): ?string
    {
        return ImageStore::url($this->path);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
