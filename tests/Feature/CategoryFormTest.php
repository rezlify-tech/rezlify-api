<?php

use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.listings.disk' => 'public', 'rezlify.listings.approval' => 'manual']);
    Storage::fake('public');
    Sanctum::actingAs(User::factory()->create());
});

function fashionAd(array $overrides = []): array
{
    return array_merge([
        'category' => 'mens-fashion',
        'title' => 'Nike Air Force 1, white',
        'description' => 'Clean white Air Force 1, worn twice. No stains, original box included.',
        'condition' => 'foreign_used',
        'price' => '45000',
        'quantity' => '1',
        'state' => 'ondo',
        'city' => 'Akure',
        'delivery' => ['meetup'],
        'specs' => ['type' => 'Shoes', 'shoe_style' => 'Sneakers', 'shoe_size' => '43', 'colour' => 'White', 'brand' => 'Nike'],
        'photos' => [UploadedFile::fake()->image('shoe.jpg', 1000, 1000)],
    ], $overrides);
}

function postFashionAd(array $data): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/listings', $data, ['Accept' => 'application/json']);
}

it('asks for shoe size on shoes, and calls used clothes "thrift"', function () {
    postFashionAd(fashionAd())
        ->assertCreated()
        ->assertJsonPath('data.conditionLabel', 'Thrift / okrika');

    $listing = Listing::first();
    expect($listing->specs)->toMatchArray(['type' => 'Shoes', 'shoe_size' => '43']);

    // The ad page shows the size in every system.
    $listing->forceFill(['status' => \App\Enums\ListingStatus::Active, 'published_at' => now()])->save();
    $rows = collect($this->getJson("/api/listings/{$listing->id}")->assertOk()->json('data.specs'));
    expect($rows->firstWhere('label', 'Shoe size')['value'])->toBe('43 (UK 9 · US 10)');
});

it('needs the details that apply, and only those', function () {
    // Shoes without a shoe size: missing.
    postFashionAd(fashionAd(['specs' => ['type' => 'Shoes', 'shoe_style' => 'Sneakers']]))
        ->assertJsonValidationErrors(['specs.shoe_size']);

    // A shirt: clothing size is needed; a shoe size sent by mistake is dropped.
    postFashionAd(fashionAd(['specs' => ['type' => 'Clothing', 'item' => 'Shirt', 'size' => 'L', 'shoe_size' => '43']]))
        ->assertCreated();

    expect(Listing::latest('id')->first()->specs)
        ->toHaveKey('size', 'L')
        ->not->toHaveKey('shoe_size');
});

it('only accepts conditions that fit the category', function () {
    postFashionAd(fashionAd(['condition' => 'refurbished']))->assertJsonValidationErrors(['condition']);
});

it('lists conditions and dependent details in the catalog', function () {
    $res = $this->getJson('/api/catalog/categories')->assertOk();

    $mens = collect($res->json('data'))->firstWhere('slug', 'fashion-beauty')['children'][0];
    $shoeSize = collect($mens['fields'])->firstWhere('key', 'shoe_size');

    expect($mens['conditions'])->toHaveKey('foreign_used', 'Thrift / okrika')
        ->and($mens['conditions'])->not->toHaveKey('refurbished')
        ->and($shoeSize['showWhen'])->toBe(['type' => ['Shoes']]);
});
