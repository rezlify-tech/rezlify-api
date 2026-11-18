<?php

use App\Enums\ListingStatus;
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

    $ad = fn (string $category, string $title, array $specs) => test()->post('/api/listings', [
        'category' => $category,
        'title' => $title,
        'description' => 'Clean item in good condition, check it before you pay. Akure pickup.',
        'condition' => 'brand_new',
        'price' => '50000',
        'quantity' => '1',
        'state' => 'ondo',
        'city' => 'Akure',
        'delivery' => ['meetup'],
        'specs' => $specs,
        'photos' => [UploadedFile::fake()->image('a.jpg', 800, 800)],
    ], ['Accept' => 'application/json'])->assertCreated();

    $ad('mens-fashion', 'Nike sneakers size 43', ['type' => 'Shoes', 'shoe_style' => 'Sneakers', 'shoe_size' => 'EU 43', 'colour' => 'White']);
    $ad('mens-fashion', 'Black Nike sneakers 41', ['type' => 'Shoes', 'shoe_style' => 'Sneakers', 'shoe_size' => 'EU 41', 'colour' => 'Black']);
    $ad('mens-fashion', 'Plain white polo shirt', ['type' => 'Clothing', 'item' => 'Polo', 'size' => 'L', 'colour' => 'White']);
    $ad('tvs', 'Samsung 55 inch smart TV', ['brand' => 'Samsung', 'screen_size' => '55', 'smart_tv' => 'yes']);
    $ad('tvs', 'LG 32 inch TV', ['brand' => 'LG', 'screen_size' => '32']);

    Listing::query()->update(['status' => ListingStatus::Active, 'published_at' => now()]);
});

function found(string $query): array
{
    return collect(test()->getJson('/api/listings?'.$query)->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
}

it('filters by a category detail', function () {
    expect(found('category=mens-fashion&f[type]=Shoes'))->toBe(['Black Nike sneakers 41', 'Nike sneakers size 43'])
        ->and(found('category=mens-fashion&f[type]=Shoes&f[shoe_size]=EU 43'))->toBe(['Nike sneakers size 43'])
        ->and(found('category=mens-fashion&f[colour]=White'))->toBe(['Nike sneakers size 43', 'Plain white polo shirt']);
});

it('filters numbers by range and yes/no details', function () {
    expect(found('category=tvs&f[screen_size]=40-'))->toBe(['Samsung 55 inch smart TV'])
        ->and(found('category=tvs&f[screen_size]=-40'))->toBe(['LG 32 inch TV'])
        ->and(found('category=tvs&f[smart_tv]=yes'))->toBe(['Samsung 55 inch smart TV']);
});

it('ignores details that are not filters for that category', function () {
    expect(found('category=tvs&f[made_up]=x&f[colour]=Red'))->toHaveCount(2) // tvs have no colour
        ->and(found('f[type]=Shoes'))->toHaveCount(5); // no category, no detail filters
});
