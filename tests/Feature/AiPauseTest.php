<?php

use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key']);
    Sanctum::actingAs(User::factory()->create());
});

it('pauses AI features when the provider is out of credit, and the site carries on', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429)]);
    $improve = fn () => test()->postJson('/api/listings/improve', ['title' => 'iphone 12 clean 4 sale', 'description' => 'very clean no scratch']);

    $this->getJson('/api/features')->assertJsonPath('aiWriting', true);

    $improve()->assertStatus(503);

    // The buttons hide, and nobody else waits on a provider that will say no.
    $this->getJson('/api/features')
        ->assertJsonPath('aiWriting', false)
        ->assertJsonPath('photoFill', false)
        ->assertJsonPath('photoSearch', false);
    $improve()->assertStatus(503);
    Http::assertSentCount(1);

    // Normal search still works.
    $this->getJson('/api/listings?q=iphone')->assertOk();
});

it('comes back by itself after the pause', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429)]);
    $this->postJson('/api/listings/improve', ['title' => 'iphone 12 clean 4 sale', 'description' => 'very clean no scratch']);
    $this->getJson('/api/features')->assertJsonPath('aiWriting', false);

    $this->travel(\App\Services\Ai\AiClient::PAUSE_MINUTES + 1)->minutes();

    $this->getJson('/api/features')->assertJsonPath('aiWriting', true);
});
