<?php

namespace App\Services\Stock;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds free photos without anyone picking them by hand, from the same two libraries as the builder's photo picker:
 * Pixabay and Pexels, whichever has a key. Used when AI builds a website.
 */
class FreePhotos
{
    public function __construct(private PexelsPhotos $pexels) {}

    public function enabled(): bool
    {
        return $this->pixabayKey() !== null || $this->pexels->enabled();
    }

    /** @return list<array{id: string, source: string|null}> */
    public function search(string $phrase, bool $wide): array
    {
        $pixabay = $this->pixabayKey() === null ? [] : $this->pixabay($phrase, $wide);
        $pexels = [];
        if ($this->pexels->enabled()) {
            $found = $this->pexels->search($phrase, 1, 12, $wide ? 'landscape' : 'portrait');
            $pexels = array_map(fn (array $p) => ['id' => $p['id'], 'source' => null], $found['photos'] ?? []);
        }

        return PexelsPhotos::interleave($pixabay, $pexels);
    }

    /** The picture file of one result, checked to be on the library's own host. */
    public function source(array $photo): ?string
    {
        if ($photo['source'] !== null) {
            return $photo['source'];
        }

        return $this->pexels->find($photo['id'])['source'] ?? null;
    }

    private function pixabay(string $phrase, bool $wide): array
    {
        $params = ['image_type' => 'photo', 'safesearch' => 'true', 'per_page' => 20, 'page' => 1, 'q' => mb_substr($phrase, 0, 100), 'orientation' => $wide ? 'horizontal' : 'vertical'];
        $cacheKey = 'pixabay:'.md5(json_encode($params));
        $body = Cache::get($cacheKey);

        if (! is_array($body)) {
            try {
                $response = Http::timeout(8)->acceptJson()->get((string) config('pixabay.base_url'), ['key' => $this->pixabayKey()] + $params);
            } catch (Throwable $e) {
                report($e);

                return [];
            }
            $body = $response->successful() ? $response->json() : null;
            if (! is_array($body)) {
                return [];
            }
            Cache::put($cacheKey, $body, now()->addDay());
        }

        $out = [];
        foreach ($this->fitting((array) ($body['hits'] ?? []), $phrase) as $hit) {
            $source = (string) ($hit['largeImageURL'] ?? $hit['webformatURL'] ?? '');
            $host = (string) parse_url($source, PHP_URL_HOST);
            if ($host === 'pixabay.com' || str_ends_with($host, '.pixabay.com')) {
                $out[] = ['id' => 'pb-'.($hit['id'] ?? md5($source)), 'source' => $source];
            }
        }

        return $out;
    }

    /**
     * Drops drawings of symbols and, for a search that asks for African scenes, pictures tagged as somewhere else;
     * those tagged African come first.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return list<array<string, mixed>>
     */
    private function fitting(array $hits, string $phrase): array
    {
        $local = preg_match('/^(african|nigerian)\b/i', $phrase) === 1;
        $unwanted = ['symbol', 'icon', 'paragraph', 'illustration'];
        if ($local) {
            $unwanted = [...$unwanted, 'asia', 'asian', 'china', 'chinese', 'japan', 'japanese', 'india', 'indian', 'korea', 'korean', 'vietnam', 'thailand'];
        }
        $first = [];
        $rest = [];
        foreach ($hits as $hit) {
            $tags = strtolower((string) ($hit['tags'] ?? ''));
            $words = preg_split('/[^a-z]+/', $tags, -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect($words, $unwanted) !== []) {
                continue;
            }
            if ($local && preg_match('/\bafrican?\b|\bblack (woman|man|girl|boy|people)\b/', $tags)) {
                $first[] = $hit;
            } else {
                $rest[] = $hit;
            }
        }

        return [...$first, ...$rest];
    }

    private function pixabayKey(): ?string
    {
        $key = config('pixabay.key');

        return is_string($key) && $key !== '' ? $key : null;
    }
}
