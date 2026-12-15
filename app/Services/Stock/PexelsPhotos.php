<?php

namespace App\Services\Stock;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Free photos from Pexels, as a second source next to Pixabay. The key stays on the server.
 * Their ids go out as "px-123" so the first (Pixabay) kind of id, a plain number, keeps working unchanged.
 */
class PexelsPhotos
{
    public const PREFIX = 'px-';

    public function enabled(): bool
    {
        $key = config('pexels.key');

        return is_string($key) && $key !== '';
    }

    /**
     * One page of photos in the same shape the photo picker already knows. Null when Pexels could not be reached.
     *
     * @return array{photos: list<array<string, mixed>>, has_more: bool}|null
     */
    public function search(string $q, int $page, int $perPage, ?string $orientation): ?array
    {
        $params = ['per_page' => $perPage, 'page' => $page];
        if ($q !== '') {
            $params['query'] = $q;
        }
        if (in_array($orientation, ['landscape', 'portrait', 'square'], true) && $q !== '') {
            $params['orientation'] = $orientation;
        }

        $body = $this->get($q !== '' ? '/search' : '/curated', $params);
        if (! is_array($body)) {
            return null;
        }

        $photos = [];
        foreach ((array) ($body['photos'] ?? []) as $p) {
            if (! is_array($p) || empty($p['id'])) {
                continue;
            }
            $thumb = $p['src']['medium'] ?? $p['src']['large'] ?? null;
            if (! $thumb) {
                continue;
            }
            $photos[] = [
                'id' => self::PREFIX.$p['id'],
                'thumb' => $thumb,
                'alt' => (string) ($p['alt'] ?? ''),
                'photographer' => (string) ($p['photographer'] ?? ''),
                'page_url' => $p['url'] ?? null,
                'width' => $p['width'] ?? null,
                'height' => $p['height'] ?? null,
            ];
        }

        return ['photos' => $photos, 'has_more' => ! empty($body['next_page'])];
    }

    /**
     * The picture file's address and credit for one photo, always read from Pexels itself and checked to be on their own host.
     *
     * @return array{source: string, photographer: string, page_url: string|null}|null
     */
    public function find(string $id): ?array
    {
        if (! preg_match('/^'.self::PREFIX.'(\d{1,12})$/', $id, $m)) {
            return null;
        }
        $photo = $this->get('/photos/'.$m[1], []);
        if (! is_array($photo)) {
            return null;
        }
        $source = (string) ($photo['src']['large2x'] ?? $photo['src']['large'] ?? $photo['src']['original'] ?? '');
        $host = (string) parse_url($source, PHP_URL_HOST);
        if ($source === '' || ($host !== 'images.pexels.com' && ! str_ends_with($host, '.pexels.com'))) {
            return null;
        }

        return ['source' => $source, 'photographer' => (string) ($photo['photographer'] ?? ''), 'page_url' => $photo['url'] ?? null];
    }

    /** Takes turns from each list, so a page shows both sources side by side. */
    public static function interleave(array $a, array $b): array
    {
        $out = [];
        for ($i = 0, $n = max(count($a), count($b)); $i < $n; $i++) {
            if (isset($a[$i])) {
                $out[] = $a[$i];
            }
            if (isset($b[$i])) {
                $out[] = $b[$i];
            }
        }

        return $out;
    }

    /** One call to Pexels, kept for 24 hours like the Pixabay ones. Failures are not kept. */
    private function get(string $path, array $params): ?array
    {
        $cacheKey = 'pexels:'.md5($path.json_encode($params));
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit;
        }

        try {
            $response = Http::withHeaders(['Authorization' => (string) config('pexels.key')])->timeout(10)->acceptJson()->get(rtrim((string) config('pexels.base_url'), '/').$path, $params);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $body = $response->successful() ? $response->json() : null;
        if (is_array($body)) {
            Cache::put($cacheKey, $body, now()->addDay());
        }

        return is_array($body) ? $body : null;
    }
}
