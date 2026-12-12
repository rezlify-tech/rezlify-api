<?php

namespace App\Models;

use App\Support\GalleryPacks;
use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** One project a photographer shares with a client, reached by a private link. */
class SiteGallery extends Model
{
    public const DOWNLOADS = ['off', 'web', 'original'];

    protected $fillable = ['showcase_site_id', 'title', 'download', 'event_date', 'is_active', 'pin', 'expires_at', 'allow_favourites'];

    protected function casts(): array
    {
        // The PIN is kept encrypted but readable, so the photographer can look it up and tell the client.
        return ['event_date' => 'date', 'is_active' => 'boolean', 'allow_favourites' => 'boolean', 'photo_limit' => 'integer', 'limit_expires_at' => 'datetime', 'pin' => 'encrypted', 'expires_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $g) {
            $g->token = $g->token ?: Str::lower(Str::random(24));
            $g->download = $g->download ?: 'web';
            $g->photo_limit = $g->photo_limit ?: GalleryPacks::freePhotos();
        });
    }

    /** A pack is paid for and still running. */
    public function hasPack(): bool
    {
        return $this->limit_expires_at !== null && $this->limit_expires_at->isFuture() && $this->photo_limit > GalleryPacks::freePhotos();
    }

    /** A pack was bought and has run out. */
    public function packExpired(): bool
    {
        return $this->limit_expires_at !== null && $this->limit_expires_at->isPast();
    }

    /** How many pictures it can hold now: its limit while a pack runs, back to the free size after the pack ends. */
    public function effectiveLimit(): int
    {
        if ($this->packExpired()) {
            return min((int) $this->photo_limit, GalleryPacks::freePhotos());
        }

        return (int) $this->photo_limit;
    }

    /** The person whose project this is. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A project does not need a website. Older ones made through a website keep pointing at it while it exists. */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Who the client sees it is from: the website's name if there is one, else the business, else the person. */
    public function byline(): array
    {
        if ($this->site) {
            return ['name' => $this->site->name, 'title' => $this->site->title];
        }

        $this->loadMissing('user.shop');

        return ['name' => null, 'title' => (string) ($this->user?->shop?->name ?: $this->user?->name ?: 'Rezlify')];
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

    /**
     * The private address a client opens. One made through a website opens on that website's address
     * (https://gracechapel.rezlify.com/gallery/abc123); every other one on Rezlify's own (https://rezlify.com/gallery/abc123).
     */
    public function shareUrl(): string
    {
        return $this->site
            ? $this->site->publicUrl('/gallery/'.$this->token)
            : config('rezlify.web_url').'/gallery/'.$this->token;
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
            return $base + ['token' => $this->token, 'site' => $this->byline()];
        }

        return $base + [
            'id' => $this->id,
            'token' => $this->token,
            'share_url' => $this->shareUrl(),
            'is_active' => $this->is_active,
            'showcase_site_id' => $this->showcase_site_id,
            'pin' => $this->pin,
            'expires_at' => $this->expires_at?->toDateString(),
            'is_expired' => $this->isExpired(),
            'photo_limit' => $this->effectiveLimit(),
            'pack_expires_at' => $this->hasPack() ? $this->limit_expires_at?->toIso8601String() : null,
            'pack_expired' => $this->packExpired(),
            'free_photos' => GalleryPacks::freePhotos(),
            'photo_count' => $photos->count(),
            'favourite_count' => $photos->filter(fn (SiteGalleryPhoto $p) => $p->favourited_at !== null)->count(),
            'cover' => ($first = $photos->first()) ? ImageStore::url($first->path) : null,
        ];
    }
}
