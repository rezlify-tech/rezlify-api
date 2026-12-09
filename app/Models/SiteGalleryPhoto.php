<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteGalleryPhoto extends Model
{
    protected $guarded = [];

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(SiteGallery::class, 'site_gallery_id');
    }

    /** Never shows where the original is kept. */
    public function present(): array
    {
        return ['id' => $this->id, 'url' => ImageStore::url($this->path), 'width' => $this->width, 'height' => $this->height];
    }
}
