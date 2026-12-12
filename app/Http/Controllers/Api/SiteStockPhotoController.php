<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ImageStore;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Stock photos for the builder's photo slots, from Pexels. The key stays on the server.
 *
 *   GET  /api/me/site/stock-photos?q=&page=&orientation=   one page of results (the newest picks when there is no search)
 *   POST /api/me/site/stock-photos/use   { id }            saves one photo on our own storage and answers like a normal upload
 */
class SiteStockPhotoController extends Controller
{
    private const PER_PAGE = 24;

    public function search(Request $request): JsonResponse
    {
        OwnerSite::resolve($request);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1', 'max:40'],
            'orientation' => ['nullable', 'in:landscape,portrait,square'],
        ]);

        if (! $this->key()) {
            return response()->json(['message' => 'Stock photos are not switched on yet.', 'enabled' => false], 503);
        }

        $q = trim((string) ($data['q'] ?? ''));
        $page = (int) ($data['page'] ?? 1);
        $params = ['per_page' => self::PER_PAGE, 'page' => $page];
        if ($q !== '') {
            $params['query'] = $q;
            if (! empty($data['orientation'])) {
                $params['orientation'] = $data['orientation'];
            }
        }
        $path = $q !== '' ? '/search' : '/curated';

        $body = Cache::remember('pexels:'.md5($path.json_encode($params)), now()->addMinutes(15), function () use ($path, $params) {
            $response = $this->pexels()->get($path, $params);

            return $response->successful() ? $response->json() : null;
        });

        if (! is_array($body)) {
            return response()->json(['message' => 'We could not reach the photo library. Please try again.'], 502);
        }

        $photos = collect($body['photos'] ?? [])->map(fn (array $p) => [
            'id' => $p['id'],
            'thumb' => $p['src']['medium'] ?? $p['src']['small'] ?? null,
            'alt' => (string) ($p['alt'] ?? ''),
            'photographer' => (string) ($p['photographer'] ?? ''),
            'page_url' => $p['url'] ?? null,
            'width' => $p['width'] ?? null,
            'height' => $p['height'] ?? null,
        ])->filter(fn (array $p) => $p['thumb'])->values()->all();

        return response()->json(['data' => $photos, 'page' => $page, 'has_more' => ! empty($body['next_page']), 'enabled' => true]);
    }

    public function use(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);

        if (! $this->key()) {
            return response()->json(['message' => 'Stock photos are not switched on yet.', 'enabled' => false], 503);
        }

        try {
            // The address comes from Pexels itself, never from the browser.
            $meta = $this->pexels()->get('/photos/'.$data['id']);
            if (! $meta->successful()) {
                return response()->json(['message' => 'That photo is not available any more. Pick another.'], 422);
            }
            $photo = $meta->json();
            $source = (string) ($photo['src']['large2x'] ?? $photo['src']['large'] ?? '');
            if (parse_url($source, PHP_URL_HOST) !== 'images.pexels.com') {
                return response()->json(['message' => 'That photo is not available any more. Pick another.'], 422);
            }

            $image = Http::timeout(20)->get($source);
            if (! $image->successful() || strlen($image->body()) > 10 * 1024 * 1024) {
                return response()->json(['message' => 'We could not fetch that photo. Please try again.'], 502);
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'We could not fetch that photo. Please try again.'], 502);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'px');
        file_put_contents($tmp, $image->body());
        try {
            if (@getimagesize($tmp) === false) {
                return response()->json(['message' => 'That photo could not be used. Pick another.'], 422);
            }
            $saved = ImageStore::store(new UploadedFile($tmp, 'pexels-'.$data['id'].'.jpg', null, null, true), "sites/{$site->id}/sections");
        } finally {
            @unlink($tmp);
        }

        return response()->json(['data' => [
            'url' => ImageStore::url($saved['path']),
            'width' => $saved['width'],
            'height' => $saved['height'],
            'credit' => ['photographer' => (string) ($photo['photographer'] ?? ''), 'url' => $photo['url'] ?? null],
        ]], 201);
    }

    private function key(): ?string
    {
        $key = config('pexels.key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function pexels()
    {
        return Http::baseUrl(rtrim((string) config('pexels.base_url'), '/'))->withHeaders(['Authorization' => (string) $this->key()])->timeout(10)->acceptJson();
    }
}
