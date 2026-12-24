<?php

use App\Services\Stock\FreePhotos;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('leaves animals out and puts African people first', function () {
    Cache::flush();
    config(['pixabay.key' => 'test-key', 'pexels.key' => null]);
    Http::preventStrayRequests();

    $hit = fn (int $id, string $tags) => ['id' => $id, 'tags' => $tags, 'largeImageURL' => "https://pixabay.com/get/{$id}.jpg"];
    Http::fake(['pixabay.com/api*' => Http::response(['hits' => [
        $hit(1, 'african grey parrot, bird, africa'),
        $hit(2, 'office, desk, laptop'),
        $hit(3, 'africa, landscape, sunset'),
        $hit(4, 'african, woman, business'),
        $hit(5, 'mongoose, animal, africa'),
    ]])]);

    $ids = array_column(app(FreePhotos::class)->search('african business team', true), 'id');

    expect($ids)->toBe(['pb-4', 'pb-2', 'pb-3']);
});

it('keeps animals when the search asks for them', function () {
    Cache::flush();
    config(['pixabay.key' => 'test-key', 'pexels.key' => null]);
    Http::preventStrayRequests();

    Http::fake(['pixabay.com/api*' => Http::response(['hits' => [
        ['id' => 9, 'tags' => 'chicken, bird, farm', 'largeImageURL' => 'https://pixabay.com/get/9.jpg'],
    ]])]);

    $ids = array_column(app(FreePhotos::class)->search('african poultry farm', true), 'id');

    expect($ids)->toBe(['pb-9']);
});

it('keeps farm animals for an agric business but not wild ones', function () {
    Cache::flush();
    config(['pixabay.key' => 'test-key', 'pexels.key' => null]);
    Http::preventStrayRequests();

    $hit = fn (int $id, string $tags) => ['id' => $id, 'tags' => $tags, 'largeImageURL' => "https://pixabay.com/get/{$id}.jpg"];
    Http::fake(['pixabay.com/api*' => Http::response(['hits' => [
        $hit(1, 'african grey parrot, bird, africa'),
        $hit(2, 'goat, animal, mammal'),
        $hit(3, 'african, woman, farmer'),
    ]])]);

    $ids = array_column(app(FreePhotos::class)->search('african business team', true, 'We are an agric company in Akure.'), 'id');

    expect($ids)->toBe(['pb-3', 'pb-2']);
});
