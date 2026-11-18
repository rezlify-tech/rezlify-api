<?php

use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key', 'rezlify.ai.photo_searches_per_day' => 2]);
});

function geminiSees(array $args): void
{
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'search_for', 'args' => $args]]]]]],
    ])]);
}

function searchPhoto(): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/search/photo', ['photo' => UploadedFile::fake()->image('shoe.jpg', 800, 800)], ['Accept' => 'application/json']);
}

it('turns a photo into a search with the category and its filters', function () {
    geminiSees([
        'is_item' => true,
        'label' => 'White Nike Air Force 1 sneakers',
        'category' => 'mens-fashion',
        'search_words' => 'Air Force 1',
        'filters' => [
            ['key' => 'type', 'value' => 'Shoes'],
            ['key' => 'shoe_style', 'value' => 'sneakers'],
            ['key' => 'colour', 'value' => 'White'],
            ['key' => 'shoe_size', 'value' => '43'], // sizes can't be seen: ignored
            ['key' => 'item', 'value' => 'Polo'],    // only for clothing: dropped
        ],
    ]);

    $res = searchPhoto()->assertOk(); // guests can use it

    expect($res->json('data'))->toBe([
        'label' => 'White Nike Air Force 1 sneakers',
        'category' => 'mens-fashion',
        'q' => 'Air Force 1',
        'brand' => null,
        'specs' => ['type' => 'Shoes', 'shoe_style' => 'Sneakers', 'colour' => 'White'],
    ]);
});

it('says so when the photo is not an item', function () {
    geminiSees(['is_item' => false]);

    searchPhoto()->assertStatus(422);
});

it('has a daily limit per person', function () {
    geminiSees(['is_item' => false]);

    searchPhoto();
    searchPhoto();
    searchPhoto()->assertStatus(429);
});

it('is off without an AI key', function () {
    config(['rezlify.ai.gemini_key' => null]);

    searchPhoto()->assertStatus(503);
    $this->getJson('/api/features')->assertJsonPath('photoSearch', false);
});
