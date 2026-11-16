<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->ads = Listing::where('status', ListingStatus::Active)->take(2)->get();
    $this->me = User::factory()->create();
    Sanctum::actingAs($this->me);
});

it('saves and unsaves an item, and a double tap is harmless', function () {
    $ad = $this->ads[0];

    $this->postJson("/api/listings/{$ad->id}/save")->assertOk()->assertJsonPath('saved', true);
    $this->postJson("/api/listings/{$ad->id}/save")->assertOk();
    expect($ad->fresh()->favorites_count)->toBe(1);

    $this->getJson('/api/me/saved/ids')->assertJsonPath('data', [$ad->id]);
    $this->getJson("/api/listings/{$ad->id}")->assertJsonPath('data.isSaved', true);

    $this->deleteJson("/api/listings/{$ad->id}/save")->assertOk()->assertJsonPath('saved', false);
    $this->deleteJson("/api/listings/{$ad->id}/save")->assertOk();
    expect($ad->fresh()->favorites_count)->toBe(0);
    $this->getJson('/api/me/saved/ids')->assertJsonPath('data', []);
});

it('lists saved items newest first, keeping sold ones marked unavailable', function () {
    [$first, $second] = $this->ads;
    $this->postJson("/api/listings/{$first->id}/save")->assertOk();
    $this->travel(1)->minutes();
    $this->postJson("/api/listings/{$second->id}/save")->assertOk();

    $first->forceFill(['status' => ListingStatus::Sold, 'sold_at' => now()])->save();

    $this->getJson('/api/me/saved')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $second->id)
        ->assertJsonPath('data.0.available', true)
        ->assertJsonPath('data.0.isSaved', true)
        ->assertJsonPath('data.1.id', $first->id)
        ->assertJsonPath('data.1.available', false);
});

it('only saves live ads, and only for signed-in people', function () {
    $ad = $this->ads[0];
    $ad->forceFill(['status' => ListingStatus::Paused])->save();
    $this->postJson("/api/listings/{$ad->id}/save")->assertNotFound();

    app('auth')->forgetGuards();
    $this->postJson("/api/listings/{$this->ads[1]->id}/save")->assertUnauthorized();
});

it('keeps each person\'s saved items separate', function () {
    $this->postJson("/api/listings/{$this->ads[0]->id}/save")->assertOk();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/me/saved/ids')->assertJsonPath('data', []);
    $this->getJson('/api/me/saved')->assertJsonPath('meta.total', 0);
});
