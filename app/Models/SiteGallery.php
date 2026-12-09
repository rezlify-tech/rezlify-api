<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** One project a photographer shares with a client, reached by a private link. */
class SiteGallery extends Model
{
    public const DOWNLOADS = ['off', 'web', 'original'];

    protected $fillable = ['title', 'download', 'event_date', 'is_active'];

    protected function casts(): array
    {
        return ['event_date' => 'date', 'is_active' => 'boolean', 'photo_limit' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $g) {
            $g->token = $g->token ?: Str::lower(Str::random(24));
            $g->download = $g->download ?: 'web';
            $g->photo_limit = $g->photo_limit ?: (int) config('rezlify.galleries.free_photos', 20);
        });
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(SiteGalleryPhoto::class)->orderBy('position')->orderBy('id');
    }

    /** The private address a client opens, e.g. https://gracechapel.rezlify.com/gallery/abc123 */
    public function shareUrl(): string
    {
        return $this->site->publicUrl('/gallery/'.$this->token);
    }

    public function present(bool $owner = false): array
    {
        $photos = $this->relationLoaded('photos') ? $this->photos : $this->photos()->get();
        $base = [
            'title' => $this->title,
            'event_date' => $this->event_date?->toDateString(),
            'download' => $this->download,
            'photos' => $photos->map(fn (SiteGalleryPhoto $p) => $p->present())->values()->all(),
        ];

        if (! $owner) {
            return $base + ['token' => $this->token, 'site' => ['name' => $this->site->name, 'title' => $this->site->title]];
        }

        return $base + [
            'id' => $this->id,
            'token' => $this->token,
            'share_url' => $this->shareUrl(),
            'is_active' => $this->is_active,
            'photo_limit' => $this->photo_limit,
            'photo_count' => $photos->count(),
            'cover' => ($first = $photos->first()) ? ImageStore::url($first->path) : null,
        ];
    }
}
