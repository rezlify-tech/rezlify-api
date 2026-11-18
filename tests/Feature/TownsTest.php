<?php

use App\Models\City;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('has every state and the smaller towns too, with map points where known', function () {
    $this->seed(StateCitySeeder::class);

    expect(State::count())->toBe(37);
    expect(City::count())->toBeGreaterThan(1000);

    $ondo = State::where('slug', 'ondo')->first();
    $igbokoda = City::where('state_id', $ondo->id)->where('slug', 'igbokoda')->first();
    expect($igbokoda)->not->toBeNull();

    $akure = City::where('state_id', $ondo->id)->where('slug', 'akure')->first();
    expect($akure->latitude)->toBeGreaterThan(7.0)->toBeLessThan(7.5);
    expect($akure->longitude)->toBeGreaterThan(5.0)->toBeLessThan(5.4);

    // Main city areas people actually use.
    $lagos = State::where('slug', 'lagos')->first();
    expect(City::where('state_id', $lagos->id)->where('slug', 'gbagada')->exists())->toBeTrue();
});

it('can run again without adding the same town twice, and keeps towns already in use', function () {
    $this->seed(StateCitySeeder::class);
    $count = City::count();

    // A town added by hand earlier stays, and an empty map point gets filled.
    $ondo = State::where('slug', 'ondo')->first();
    City::create(['state_id' => $ondo->id, 'name' => 'Oda', 'slug' => 'oda']);
    City::where('state_id', $ondo->id)->where('slug', 'akure')->update(['latitude' => null, 'longitude' => null]);

    $this->seed(StateCitySeeder::class);

    expect(City::count())->toBe($count + 1);
    expect(City::where('slug', 'oda')->exists())->toBeTrue();
    expect(City::where('state_id', $ondo->id)->where('slug', 'akure')->value('latitude'))->not->toBeNull();
});

it('lists the new towns for the website, and accepts them on a profile', function () {
    $this->seed(StateCitySeeder::class);

    $ondo = collect($this->getJson('/api/catalog/locations')->assertOk()->json('data'))->firstWhere('slug', 'ondo');
    expect(collect($ondo['cities'])->pluck('name'))->toContain('Akungba-Akoko', 'Igbokoda', 'Akure');

    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    Sanctum::actingAs($user = User::factory()->create()->fresh());
    $this->patchJson('/api/me/profile', ['name' => 'Bisi', 'state' => 'ondo', 'city' => 'Akungba-Akoko'])->assertOk();

    expect($user->fresh()->city->name)->toBe('Akungba-Akoko');
});
