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
    /** Tags of wild animals and the wild. Left out unless the search names one, or the business is about wildlife. */
    private const WILD = [
        'wildlife', 'safari', 'zoo', 'elephant', 'elephants', 'lion', 'lions', 'giraffe', 'zebra', 'monkey', 'ape', 'gorilla',
        'mongoose', 'meerkat', 'parrot', 'reptile', 'savanna', 'savannah', 'rhino', 'hippo', 'cheetah', 'leopard', 'buffalo',
        'antelope', 'crocodile', 'snake', 'lizard', 'penguin',
    ];

    /**
     * Tags of a live animal of any kind, farm animals and pets among them. Left out unless the search names an animal,
     * or the business is about farming or pets. Food is not caught: a plate of chicken is not tagged as an animal.
     */
    private const LIVE = ['animal', 'animals', 'mammal', 'bird', 'birds', 'livestock', 'cattle', 'cows', 'goats', 'sheep', 'pigs'];

    /** Animals a search may name. */
    private const NAMED = [
        'cow', 'goat', 'pig', 'ram', 'horse', 'rabbit', 'snail', 'snails', 'grasscutter', 'chicken', 'chickens', 'hen', 'duck', 'fish',
        'catfish', 'bee', 'bees', 'dog', 'dogs', 'cat', 'cats', 'puppy', 'kitten',
    ];

    /** Words of a business that keeps, feeds or treats animals, or farms at all. */
    private const FARMING = '/\b(agri\w*|agro\w*|farm\w*|ranch\w*|livestock|poultry|dairy|piggery|fisher(y|ies)|hatchery|veterinar\w*|vets?|pets?|apiary)\b/i';

    /** Words of a business about wild animals. */
    private const WILDLIFE = '/\b(safari\w*|wildlife|zoo|game reserve)\b/i';

    /** Tags that mean there is a person in the picture. */
    private const PEOPLE = [
        'woman', 'women', 'man', 'men', 'girl', 'boy', 'people', 'person', 'businessman', 'businesswoman', 'child', 'children', 'family',
        'lady', 'guy', 'student', 'students', 'team', 'female', 'male', 'portrait', 'model', 'face',
    ];

    public function __construct(private PexelsPhotos $pexels) {}

    public function enabled(): bool
    {
        return $this->pixabayKey() !== null || $this->pexels->enabled();
    }

    /**
     * @param  string  $about  what the business is, so an agric or pet business keeps its animals
     * @return list<array{id: string, source: string|null}>
     */
    public function search(string $phrase, bool $wide, string $about = ''): array
    {
        $pixabay = $this->pixabayKey() === null ? [] : $this->pixabay($phrase, $wide, $about);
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

    private function pixabay(string $phrase, bool $wide, string $about): array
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
        foreach ($this->fitting((array) ($body['hits'] ?? []), $phrase, $about) as $hit) {
            $source = (string) ($hit['largeImageURL'] ?? $hit['webformatURL'] ?? '');
            $host = (string) parse_url($source, PHP_URL_HOST);
            if ($host === 'pixabay.com' || str_ends_with($host, '.pixabay.com')) {
                $out[] = ['id' => 'pb-'.($hit['id'] ?? md5($source)), 'source' => $source];
            }
        }

        return $out;
    }

    /**
     * Drops drawings of symbols, animals that do not belong on this website and, for a search that asks for African scenes,
     * pictures tagged as somewhere else; pictures of people tagged African come first.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return list<array<string, mixed>>
     */
    private function fitting(array $hits, string $phrase, string $about = ''): array
    {
        $local = preg_match('/^(african|nigerian)\b/i', $phrase) === 1;
        $unwanted = ['symbol', 'icon', 'paragraph', 'illustration'];
        if ($local) {
            $unwanted = [...$unwanted, 'asia', 'asian', 'china', 'chinese', 'japan', 'japanese', 'india', 'indian', 'korea', 'korean', 'vietnam', 'thailand'];
        }
        $asked = preg_split('/[^a-z]+/', strtolower($phrase), -1, PREG_SPLIT_NO_EMPTY);
        $askedWild = array_intersect($asked, self::WILD) !== [];
        $askedAnimal = $askedWild || array_intersect($asked, [...self::LIVE, ...self::NAMED]) !== [];
        $wild = $askedWild || preg_match(self::WILDLIFE, $phrase.' '.$about) === 1;
        if (! $wild) {
            $unwanted = [...$unwanted, ...self::WILD];
        }
        if (! $wild && ! $askedAnimal && preg_match(self::FARMING, $phrase.' '.$about) !== 1) {
            $unwanted = [...$unwanted, ...self::LIVE];
        }
        $first = [];
        $rest = [];
        foreach ($hits as $hit) {
            $tags = strtolower((string) ($hit['tags'] ?? ''));
            $words = preg_split('/[^a-z]+/', $tags, -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect($words, $unwanted) !== []) {
                continue;
            }
            // "Africa" alone is also how a landscape is tagged, so only a picture of people moves to the front.
            $person = preg_match('/\bblack (woman|man|girl|boy|people)\b/', $tags) === 1
                || (preg_match('/\bafrican?\b/', $tags) === 1 && array_intersect($words, self::PEOPLE) !== []);
            // A search for an animal is happy with any picture tagged African.
            if ($local && ($person || ($askedAnimal && preg_match('/\bafrican?\b/', $tags) === 1))) {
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
