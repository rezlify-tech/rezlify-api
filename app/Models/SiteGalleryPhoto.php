<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteGalleryPhoto extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['favourited_at' => 'datetime'];
    }

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(SiteGallery::class, 'site_gallery_id');
    }

    /** Never shows where the original is kept. */
    public function present(bool $owner = false): array
    {
        $out = ['id' => $this->id, 'url' => ImageStore::url($this->path), 'width' => $this->width, 'height' => $this->height, 'favourite' => $this->favourited_at !== null];

        // Only the photographer sees the file name, so they can find the client's picks among their originals.
        return $owner ? $out + ['name' => $this->original_name] : $out;
    }
}
