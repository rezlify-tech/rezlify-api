<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteGallery;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/sites/{name}/albums   the projects an owner chose to show on their website.
 * A project behind a PIN is listed by name only: its pictures stay on its own private page.
 */
class SiteAlbumController extends Controller
{
    private const MAX_ALBUMS = 24;

    private const MAX_PHOTOS = 60;

    public function index(string $name): JsonResponse
    {
        $site = Site::query()->where('name', $name)->whereNull('suspended_at')->firstOrFail();

        $albums = SiteGallery::query()
            ->where('showcase_site_id', $site->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('photos')
            ->orderByDesc('event_date')
            ->orderByDesc('id')
            ->limit(self::MAX_ALBUMS)
            ->get();

        return response()->json(['data' => $albums->map(fn (SiteGallery $g) => $this->present($g, $site))->values()->all()])
            ->header('Cache-Control', 'public, max-age=30');
    }

    private function present(SiteGallery $gallery, Site $site): array
    {
        $locked = $gallery->hasPin();
        $photos = $gallery->photos;

        return [
            'title' => $gallery->title,
            'token' => $gallery->token,
            'event_date' => $gallery->event_date?->toDateString(),
            'count' => $photos->count(),
            'locked' => $locked,
            'cover' => ! $locked && ($first = $photos->first()) ? ImageStore::url($first->path) : null,
            'url' => $site->publicUrl('/gallery/'.$gallery->token),
            'photos' => $locked ? [] : $photos->take(self::MAX_PHOTOS)->map(fn ($p) => ['url' => ImageStore::url($p->path), 'width' => $p->width, 'height' => $p->height])->values()->all(),
        ];
    }
}
