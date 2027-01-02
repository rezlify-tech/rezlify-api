<?php

namespace App\Services\Rezai;

use App\Services\Stock\PexelsPhotos;
use Illuminate\Support\Facades\Http;
use Throwable;

/** One stock photo for a website: Pexels first, then Pixabay. Each failure says why. */
class Photos
{
    /**
     * @param  list<string>  $used  photos this website already has, so none appears twice
     * @return array{body: string|null, source: string|null, id: string|null, why: list<string>}
     */
    public static function get(string $words, array $used = []): array
    {
        $why = [];
        foreach (['Pexels' => 'pexels', 'Pixabay' => 'pixabay'] as $source => $method) {
            try {
                if (! filled(config("{$method}.key"))) {
                    throw new RezaiProblem('no key is set');
                }
                [$id, $url] = self::{$method}($words, $used);
                $image = Http::timeout(20)->get($url);
                if (! $image->successful() || strlen($image->body()) > 3 * 1024 * 1024 || ! @getimagesizefromstring($image->body())) {
                    throw new RezaiProblem("the picture could not be downloaded ({$image->status()})");
                }

                return ['body' => $image->body(), 'source' => $source, 'id' => $id, 'why' => $why];
            } catch (RezaiProblem $e) {
                $why[] = "{$source}: {$e->getMessage()}";
            } catch (Throwable $e) {
                report($e);
                $why[] = "{$source}: could not be reached";
            }
        }

        return ['body' => null, 'source' => null, 'id' => null, 'why' => $why];
    }

    /** @return list<array{id: string, thumb: string, alt: string}> pictures for a person to choose from */
    public static function search(string $words): array
    {
        $a = $b = [];
        if (filled(config('pexels.key'))) {
            $a = array_map(fn ($p) => ['id' => $p['id'], 'thumb' => $p['thumb'], 'alt' => $p['alt']], app(PexelsPhotos::class)->search($words, 1, 12, null)['photos'] ?? []);
        }
        if (filled(config('pixabay.key'))) {
            try {
                $res = Http::timeout(10)->acceptJson()->get((string) config('pixabay.base_url'), [
                    'key' => config('pixabay.key'), 'q' => mb_substr($words, 0, 100), 'image_type' => 'photo', 'safesearch' => 'true', 'per_page' => 24,
                ]);
                $b = collect($res->successful() ? $res->json('hits', []) : [])->filter(fn ($h) => isset($h['id'], $h['webformatURL']))
                    ->map(fn ($h) => ['id' => 'pb-'.$h['id'], 'thumb' => (string) $h['webformatURL'], 'alt' => (string) ($h['tags'] ?? '')])->values()->all();
            } catch (Throwable $e) {
                report($e);
            }
        }
        if ($a === [] && $b === []) {
            throw new RezaiProblem('No pictures came back. Try other words.');
        }

        return array_slice(PexelsPhotos::interleave($a, $b), 0, 24);
    }

    /** The picture itself, asked for by its id from the library it came from. */
    public static function download(string $id): string
    {
        $no = new RezaiProblem('That picture could not be downloaded. Choose another.');
        try {
            if (str_starts_with($id, 'px-')) {
                $url = (string) (app(PexelsPhotos::class)->find($id)['source'] ?? '');
            } else {
                $hit = Http::timeout(10)->acceptJson()->get((string) config('pixabay.base_url'), ['key' => config('pixabay.key'), 'id' => substr($id, 3)])->json('hits.0', []);
                $url = (string) (($hit['largeImageURL'] ?? '') ?: ($hit['webformatURL'] ?? ''));
                $host = (string) parse_url($url, PHP_URL_HOST);
                $url = $host === 'pixabay.com' || str_ends_with($host, '.pixabay.com') ? $url : '';
            }
            $image = $url === '' ? null : Http::timeout(20)->get($url);
        } catch (Throwable $e) {
            report($e);
            throw $no;
        }
        if (! $image?->successful() || strlen($image->body()) > 8 * 1024 * 1024 || ! @getimagesizefromstring($image->body())) {
            throw $no;
        }

        return $image->body();
    }

    /** @return array{0: string, 1: string} which photo, and where to download it */
    private static function pexels(string $words, array $used): array
    {
        $pexels = app(PexelsPhotos::class);
        $found = $pexels->search($words, 1, 15, null);
        if ($found === null) {
            throw new RezaiProblem('the search was refused or did not answer (check the key)');
        }
        $ids = array_column($found['photos'], 'id');
        // The first one this website does not have yet; if it has them all, the first again.
        $id = current(array_diff($ids, $used)) ?: ($ids[0] ?? null);
        $photo = $id ? $pexels->find($id) : null;

        return $photo ? [$id, $photo['source']] : throw new RezaiProblem('no photo found');
    }

    /** @return array{0: string, 1: string} */
    private static function pixabay(string $words, array $used): array
    {
        $res = Http::timeout(10)->acceptJson()->get((string) config('pixabay.base_url'), [
            'key' => config('pixabay.key'), 'q' => mb_substr($words, 0, 100), 'image_type' => 'photo', 'safesearch' => 'true', 'per_page' => 15,
        ]);
        if (! $res->successful()) {
            throw new RezaiProblem("the search was refused ({$res->status()})");
        }
        $hits = collect($res->json('hits', []))->map(fn ($h) => ['id' => 'pb-'.($h['id'] ?? md5(json_encode($h))), 'url' => (string) (($h['largeImageURL'] ?? '') ?: ($h['webformatURL'] ?? ''))]);
        $hit = $hits->first(fn ($h) => ! in_array($h['id'], $used, true)) ?? $hits->first();
        $host = (string) parse_url($hit['url'] ?? '', PHP_URL_HOST);

        return $host === 'pixabay.com' || str_ends_with($host, '.pixabay.com') ? [$hit['id'], $hit['url']] : throw new RezaiProblem('no photo found');
    }
}
