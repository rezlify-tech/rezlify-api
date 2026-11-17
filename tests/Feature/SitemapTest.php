<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists live ads and their sellers, and nothing hidden', function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $paused = Listing::where('status', ListingStatus::Active)->first();
    $paused->forceFill(['status' => ListingStatus::Paused])->save();

    $res = $this->getJson('/api/sitemap')->assertOk();
    $ids = collect($res->json('listings'))->pluck('id');

    expect($ids)->not->toContain($paused->id)
        ->and($ids->count())->toBe(Listing::where('status', ListingStatus::Active)->count())
        ->and($res->json('listings.0'))->toHaveKeys(['id', 'slug', 'updatedAt'])
        ->and($res->json('sellers'))->not->toBeEmpty();
});

it('has no share image for hidden ads', function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $ad = Listing::where('status', ListingStatus::Active)->first();
    $ad->forceFill(['status' => ListingStatus::Paused])->save();

    $this->get("/api/listings/{$ad->id}/share.jpg")->assertNotFound();
});
