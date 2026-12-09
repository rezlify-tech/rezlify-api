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

    protected $fillable = ['title', 'download', 'event_date', 'is_active', 'pin', 'expires_at', 'allow_favourites'];

    protected function casts(): array
    {
        // The PIN is kept encrypted but readable, so the photographer can look it up and tell the client.
        return ['event_date' => 'date', 'is_active' => 'boolean', 'allow_favourites' => 'boolean', 'photo_limit' => 'integer', 'pin' => 'encrypted', 'expires_at' => 'datetime'];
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

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function hasPin(): bool
    {
        return filled($this->pin);
    }

    /**
     * What someone who knows the PIN carries from then on (the web app keeps it in a cookie), so the PIN itself is not
     * sent again. It depends on the PIN, so changing the PIN signs everyone out.
     */
    public function accessKey(): string
    {
        return hash_hmac('sha256', $this->token.'|'.$this->pin, (string) config('app.key'));
    }

    /** May this visitor see the pictures: no PIN is set, or they carry the key that matches it. */
    public function allows(?string $access): bool
    {
        return ! $this->hasPin() || (filled($access) && hash_equals($this->accessKey(), (string) $access));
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
            'allow_favourites' => $this->allow_favourites,
            'photos' => $photos->map(fn (SiteGalleryPhoto $p) => $p->present($owner))->values()->all(),
        ];

        if (! $owner) {
            return $base + ['token' => $this->token, 'site' => ['name' => $this->site->name, 'title' => $this->site->title]];
        }

        return $base + [
            'id' => $this->id,
            'token' => $this->token,
            'share_url' => $this->shareUrl(),
            'is_active' => $this->is_active,
            'pin' => $this->pin,
            'expires_at' => $this->expires_at?->toDateString(),
            'is_expired' => $this->isExpired(),
            'photo_limit' => $this->photo_limit,
            'photo_count' => $photos->count(),
            'favourite_count' => $photos->filter(fn (SiteGalleryPhoto $p) => $p->favourited_at !== null)->count(),
            'cover' => ($first = $photos->first()) ? ImageStore::url($first->path) : null,
        ];
    }
}
