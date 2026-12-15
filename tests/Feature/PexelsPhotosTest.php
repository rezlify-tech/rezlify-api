<?php

use App\Services\Stock\PexelsPhotos;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Cache::flush());

function pxPhoto(int $id, string $host = 'images.pexels.com'): array
{
    return ['id' => $id, 'width' => 4000, 'height' => 3000, 'url' => "https://www.pexels.com/photo/{$id}/", 'photographer' => 'Ada Obi', 'alt' => 'A bakery counter', 'src' => ['medium' => "https://{$host}/m{$id}.jpg", 'large' => "https://{$host}/l{$id}.jpg", 'large2x' => "https://{$host}/x{$id}.jpg"]];
}

it('stays off until there is a key', function () {
    config(['pexels.key' => null]);
    expect((new PexelsPhotos)->enabled())->toBeFalse();

    config(['pexels.key' => 'k']);
    expect((new PexelsPhotos)->enabled())->toBeTrue();
});

it('turns a search into the shape the photo picker knows, with ids that cannot be mistaken for Pixabay ones', function () {
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/v1/search*' => Http::response(['photos' => [pxPhoto(11), pxPhoto(12)], 'next_page' => 'https://api.pexels.com/v1/search?page=2'])]);

    $r = (new PexelsPhotos)->search('bakery', 1, 12, 'landscape');

    expect($r['has_more'])->toBeTrue()
        ->and($r['photos'])->toHaveCount(2)
        ->and($r['photos'][0])->toMatchArray(['id' => 'px-11', 'photographer' => 'Ada Obi', 'alt' => 'A bakery counter', 'page_url' => 'https://www.pexels.com/photo/11/']);
    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'k') && $req['query'] === 'bakery' && $req['orientation'] === 'landscape');
});

it('shows the picks of the day when nothing is searched', function () {
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/v1/curated*' => Http::response(['photos' => [pxPhoto(5)]])]);

    $r = (new PexelsPhotos)->search('', 1, 12, null);

    expect($r['photos'])->toHaveCount(1)->and($r['has_more'])->toBeFalse();
});

it('says nothing when Pexels cannot be reached, and keeps good answers for a day', function () {
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/*' => Http::response([], 500)]);
    expect((new PexelsPhotos)->search('x', 1, 12, null))->toBeNull();

    Http::fake(['api.pexels.com/*' => Http::response(['photos' => [pxPhoto(1)]])]);
    (new PexelsPhotos)->search('y', 1, 12, null);
    (new PexelsPhotos)->search('y', 1, 12, null);
    Http::assertSentCount(2);
});

it('finds the picture file only on Pexels itself', function () {
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/v1/photos/7' => Http::response(pxPhoto(7)), 'api.pexels.com/v1/photos/8' => Http::response(pxPhoto(8, 'evil.example.com'))]);

    expect((new PexelsPhotos)->find('px-7')['source'])->toBe('https://images.pexels.com/x7.jpg')
        ->and((new PexelsPhotos)->find('px-8'))->toBeNull()
        ->and((new PexelsPhotos)->find('7'))->toBeNull()
        ->and((new PexelsPhotos)->find('px-../x'))->toBeNull();
});

it('takes turns between two sources', function () {
    expect(PexelsPhotos::interleave([1, 2, 3], ['a']))->toBe([1, 'a', 2, 3])
        ->and(PexelsPhotos::interleave([], ['a', 'b']))->toBe(['a', 'b']);
});
