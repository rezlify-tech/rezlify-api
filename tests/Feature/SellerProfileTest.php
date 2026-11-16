<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->seller = Listing::where('title', 'like', 'iPhone 13%')->first()->user; // Tunde
});

it('shows a seller\'s public profile and live ads', function () {
    $live = Listing::where('user_id', $this->seller->id)->where('status', ListingStatus::Active)->count();

    $res = $this->getJson("/api/users/{$this->seller->id}")
        ->assertOk()
        ->assertJsonPath('seller.name', $this->seller->name)
        ->assertJsonPath('seller.isVerified', true)
        ->assertJsonPath('seller.activeListings', $live)
        ->assertJsonPath('seller.completedSales', 0)
        ->assertJsonMissingPath('seller.email')
        ->assertJsonMissingPath('seller.phone');

    expect($res->json('data'))->toHaveCount($live)
        ->and(collect($res->json('data'))->pluck('seller.id')->unique()->all())->toBe([$this->seller->id]);
});

it('hides paused ads and suspended sellers', function () {
    $ad = Listing::where('user_id', $this->seller->id)->first();
    $ad->forceFill(['status' => ListingStatus::Paused])->save();

    $ids = collect($this->getJson("/api/users/{$this->seller->id}")->json('data'))->pluck('id');
    expect($ids)->not->toContain($ad->id);

    $this->seller->forceFill(['status' => 'suspended'])->save();
    $this->getJson("/api/users/{$this->seller->id}")->assertNotFound();
});

it('can filter search to one seller', function () {
    $other = User::where('id', '!=', $this->seller->id)->whereHas('listings')->first();

    $ids = collect($this->getJson("/api/listings?seller={$this->seller->id}")->json('data'))->pluck('seller.id')->unique();
    expect($ids->all())->toBe([$this->seller->id])->and($ids)->not->toContain($other->id);
});
