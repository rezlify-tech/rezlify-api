<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.listings.disk' => 'public', 'rezlify.listings.approval' => 'manual']);
    Storage::fake('public');
});

function freeAd(array $overrides = []): array
{
    return array_merge([
        'category' => 'mobile-phones',
        'title' => 'Old Nokia phone, still works',
        'description' => 'Giving away my old Nokia. Battery holds a day. Pick up in Akure.',
        'condition' => 'nigerian_used',
        'free' => '1',
        'price' => '50,000', // ignored: free means ₦0
        'negotiable' => '1',
        'quantity' => '1',
        'state' => 'ondo',
        'city' => 'Akure',
        'delivery' => ['meetup'],
        'specs' => ['brand' => 'Nokia', 'model' => '3310', 'storage' => '16GB'],
        'photos' => [UploadedFile::fake()->image('front.jpg', 1200, 1600)],
    ], $overrides);
}

it('posts a free item at ₦0, not negotiable', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->post('/api/listings', freeAd(), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.price', 0)
        ->assertJsonPath('data.isFree', true)
        ->assertJsonPath('data.isNegotiable', false);
});

it('still needs a real price when the item is not free', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->post('/api/listings', freeAd(['free' => '0', 'price' => '0']), ['Accept' => 'application/json'])
        ->assertJsonValidationErrors(['price']);
});

it('finds free items with the free filter, and never offers Buy now on them', function () {
    Sanctum::actingAs(User::factory()->create());
    $this->post('/api/listings', freeAd(), ['Accept' => 'application/json'])->assertCreated();
    Listing::query()->update(['status' => ListingStatus::Active, 'published_at' => now()]);

    $res = $this->getJson('/api/listings?free=1')->assertOk();

    expect($res->json('meta.total'))->toBe(1)
        ->and($res->json('data.0.isFree'))->toBeTrue()
        ->and($res->json('data.0.canBuyNow'))->toBeFalse();

    $this->getJson('/api/listings/shelves')->assertOk()->assertJsonCount(1, 'data.free');
});
