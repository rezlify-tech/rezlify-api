<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Stock\PexelsPhotos;
use App\Support\ImageStore;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stock photos for the builder's photo slots, from Pixabay and Pexels. The keys stay on the server.
 * With both switched on, a page of results takes turns between them; if one is down, the other answers alone.
 *
 *   GET  /api/me/site/stock-photos?q=&page=&orientation=   one page of results (popular picks when there is no search)
 *   POST /api/me/site/stock-photos/use   { id }            saves one photo on our own storage and answers like a normal upload
 *
 * Both ask for results to be cached for 24 hours and for credit; Pixabay also asks for photos to be copied to our own storage, not hot-linked. All of that is done here.
 */
class SiteStockPhotoController extends Controller
{
    private const PER_PAGE = 24;

    public function search(Request $request): JsonResponse
    {
        OwnerSite::resolve($request);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1', 'max:20'],
            'orientation' => ['nullable', 'in:landscape,portrait,square'],
        ]);

        $pexels = app(PexelsPhotos::class);
        if (! $this->key() && ! $pexels->enabled()) {
            return response()->json(['message' => 'Stock photos are not switched on yet.', 'enabled' => false], 503);
        }

        $q = trim((string) ($data['q'] ?? ''));
        $page = (int) ($data['page'] ?? 1);
        $both = $this->key() && $pexels->enabled();
        $perPage = $both ? self::PER_PAGE / 2 : self::PER_PAGE;

        $mine = null;
        if ($this->key()) {
            $params = ['image_type' => 'photo', 'safesearch' => 'true', 'per_page' => $perPage, 'page' => $page];
            if ($q !== '') {
                $params['q'] = $q;
            }
            if (! empty($data['orientation']) && $data['orientation'] !== 'square') {
                $params['orientation'] = $data['orientation'] === 'portrait' ? 'vertical' : 'horizontal';
            }
            $body = $this->fetch($params);
            if (is_array($body)) {
                $photos = collect($body['hits'] ?? [])->map(fn (array $p) => [
                    'id' => $p['id'],
                    'thumb' => $p['webformatURL'] ?? $p['previewURL'] ?? null,
                    'alt' => (string) ($p['tags'] ?? ''),
                    'photographer' => (string) ($p['user'] ?? ''),
                    'page_url' => $p['pageURL'] ?? null,
                    'width' => $p['imageWidth'] ?? null,
                    'height' => $p['imageHeight'] ?? null,
                ])->filter(fn (array $p) => $p['thumb'])->values()->all();
                $mine = ['photos' => $photos, 'has_more' => (int) ($body['totalHits'] ?? 0) > $page * $perPage];
            }
        }

        $theirs = $pexels->enabled() ? $pexels->search($q, $page, $perPage, $data['orientation'] ?? null) : null;

        if ($mine === null && $theirs === null) {
            return response()->json(['message' => 'We could not reach the photo library. Please try again.'], 502);
        }

        $photos = PexelsPhotos::interleave($mine['photos'] ?? [], $theirs['photos'] ?? []);

        return response()->json(['data' => $photos, 'page' => $page, 'has_more' => (bool) (($mine['has_more'] ?? false) || ($theirs['has_more'] ?? false)), 'enabled' => true]);
    }

    public function use(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $request->validate(['id' => ['required', 'regex:/^(px-)?\d{1,12}$/']]);
        $id = (string) $data['id'];
        $pexels = app(PexelsPhotos::class);
        $isPexels = str_starts_with($id, PexelsPhotos::PREFIX);

        if ($isPexels ? ! $pexels->enabled() : ! $this->key()) {
            return response()->json(['message' => 'Stock photos are not switched on yet.', 'enabled' => false], 503);
        }
        if (! $isPexels && (int) $id < 1) {
            throw ValidationException::withMessages(['id' => 'Pick a photo from the list.']);
        }

        try {
            if ($isPexels) {
                // The address comes from Pexels itself, never from the browser.
                $found = $pexels->find($id);
                if ($found === null) {
                    return response()->json(['message' => 'That photo is not available any more. Pick another.'], 422);
                }
                $source = $found['source'];
                $credit = ['photographer' => $found['photographer'], 'url' => $found['page_url']];
                $name = 'pexels-'.substr($id, strlen(PexelsPhotos::PREFIX)).'.jpg';
            } else {
                // The address comes from Pixabay itself, never from the browser.
                $body = $this->fetch(['id' => (int) $id]);
                $photo = is_array($body) ? ($body['hits'][0] ?? null) : null;
                $source = is_array($photo) ? (string) ($photo['largeImageURL'] ?? $photo['webformatURL'] ?? '') : '';
                if ($source === '' || parse_url($source, PHP_URL_HOST) !== 'pixabay.com' && ! str_ends_with((string) parse_url($source, PHP_URL_HOST), '.pixabay.com')) {
                    return response()->json(['message' => 'That photo is not available any more. Pick another.'], 422);
                }
                $credit = ['photographer' => (string) ($photo['user'] ?? ''), 'url' => $photo['pageURL'] ?? null];
                $name = 'pixabay-'.$id.'.jpg';
            }

            $image = Http::timeout(20)->get($source);
            if (! $image->successful() || strlen($image->body()) > 10 * 1024 * 1024) {
                return response()->json(['message' => 'We could not fetch that photo. Please try again.'], 502);
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'We could not fetch that photo. Please try again.'], 502);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pb');
        file_put_contents($tmp, $image->body());
        try {
            if (@getimagesize($tmp) === false) {
                return response()->json(['message' => 'That photo could not be used. Pick another.'], 422);
            }
            $saved = ImageStore::store(new UploadedFile($tmp, $name, null, null, true), "sites/{$site->id}/sections");
        } finally {
            @unlink($tmp);
        }

        return response()->json(['data' => [
            'url' => ImageStore::url($saved['path']),
            'width' => $saved['width'],
            'height' => $saved['height'],
            'credit' => $credit,
        ]], 201);
    }

    /** One call to Pixabay, kept for 24 hours as their rules ask. Failures are not kept. */
    private function fetch(array $params): ?array
    {
        $cacheKey = 'pixabay:'.md5(json_encode($params));
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit;
        }

        $response = Http::timeout(10)->acceptJson()->get((string) config('pixabay.base_url'), ['key' => $this->key()] + $params);
        $body = $response->successful() ? $response->json() : null;
        if (is_array($body)) {
            Cache::put($cacheKey, $body, now()->addDay());
        }

        return is_array($body) ? $body : null;
    }

    private function key(): ?string
    {
        $key = config('pixabay.key');

        return is_string($key) && $key !== '' ? $key : null;
    }
}
