<?php

namespace App\Services\Rezai;

use App\Services\Stock\PexelsPhotos;
use Illuminate\Support\Facades\Http;
use Throwable;

/** One stock photo for a website: Pexels first, then Pixabay. Each failure says why. */
class Photos
{
    /** @return array{body: string|null, source: string|null, why: list<string>} */
    public static function get(string $words): array
    {
        $why = [];
        foreach (['Pexels' => 'pexels', 'Pixabay' => 'pixabay'] as $source => $method) {
            try {
                if (! filled(config("{$method}.key"))) {
                    throw new RezaiProblem('no key is set');
                }
                $image = Http::timeout(20)->get(self::{$method}($words));
                if (! $image->successful() || strlen($image->body()) > 3 * 1024 * 1024 || ! @getimagesizefromstring($image->body())) {
                    throw new RezaiProblem("the picture could not be downloaded ({$image->status()})");
                }

                return ['body' => $image->body(), 'source' => $source, 'why' => $why];
            } catch (RezaiProblem $e) {
                $why[] = "{$source}: {$e->getMessage()}";
            } catch (Throwable $e) {
                report($e);
                $why[] = "{$source}: could not be reached";
            }
        }

        return ['body' => null, 'source' => null, 'why' => $why];
    }

    private static function pexels(string $words): string
    {
        $pexels = app(PexelsPhotos::class);
        $found = $pexels->search($words, 1, 3, null);
        if ($found === null) {
            throw new RezaiProblem('the search was refused or did not answer (check the key)');
        }
        $photo = isset($found['photos'][0]) ? $pexels->find($found['photos'][0]['id']) : null;

        return $photo['source'] ?? throw new RezaiProblem('no photo found');
    }

    private static function pixabay(string $words): string
    {
        $res = Http::timeout(10)->acceptJson()->get((string) config('pixabay.base_url'), [
            'key' => config('pixabay.key'), 'q' => mb_substr($words, 0, 100), 'image_type' => 'photo', 'safesearch' => 'true', 'per_page' => 3,
        ]);
        if (! $res->successful()) {
            throw new RezaiProblem("the search was refused ({$res->status()})");
        }
        $url = (string) ($res->json('hits.0.largeImageURL') ?: $res->json('hits.0.webformatURL'));
        $host = (string) parse_url($url, PHP_URL_HOST);

        return $host === 'pixabay.com' || str_ends_with($host, '.pixabay.com') ? $url : throw new RezaiProblem('no photo found');
    }
}
