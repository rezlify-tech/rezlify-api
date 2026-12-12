<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SitePage extends Model
{
    protected $fillable = ['key', 'slug', 'title', 'position', 'is_visible', 'show_in_menu', 'menu_parent', 'seo_title', 'seo_description'];

    protected function casts(): array
    {
        return ['is_visible' => 'boolean', 'show_in_menu' => 'boolean'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(SiteSection::class)->orderBy('position');
    }
}
