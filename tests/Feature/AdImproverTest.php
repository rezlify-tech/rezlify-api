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
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key', 'rezlify.ai.suggestions_per_day' => 5]);
    Sanctum::actingAs(User::factory()->create());
});

function geminiWrites(array $args): void
{
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'improve_ad', 'args' => $args]]]]]],
    ])]);
}

function improve(array $data = []): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/listings/improve', array_merge([
        'category' => 'mobile-phones',
        'title' => 'iphone 12 clean 4 sale!!!',
        'description' => 'very clean no scratch battery 86 call me 08031234567',
        'condition' => 'foreign_used',
        'specs' => ['brand' => 'Apple', 'model' => 'iPhone 12', 'storage' => '128GB', 'imei' => '356789012345678'],
    ], $data));
}

it('rewrites the title and description, and strips contact details', function () {
    geminiWrites([
        'title' => 'Apple iPhone 12, 128GB, foreign used',
        'description' => 'Foreign used iPhone 12 with 128GB storage. Very clean with no scratches. Battery health 86%. Call 0803 123 4567 or visit https://x.example',
    ]);

    $res = improve()->assertOk();

    expect($res->json('data.title'))->toBe('Apple iPhone 12, 128GB, foreign used')
        ->and($res->json('data.description'))->not->toContain('0803')
        ->and($res->json('data.description'))->not->toContain('http');

    // The private IMEI is never sent to the AI; the seller's own words and details are.
    Http::assertSent(function ($req) {
        $prompt = collect($req['contents'][0]['parts'])->pluck('text')->implode(' ');

        return ! str_contains($prompt, '356789012345678') && str_contains($prompt, 'storage: 128GB') && str_contains($prompt, 'Foreign used');
    });
});

it('keeps the seller\'s words when the AI gives nothing usable', function () {
    geminiWrites(['title' => 'x', 'description' => '']);

    improve()->assertStatus(422);
});

it('needs something to work with', function () {
    improve(['title' => 'hi', 'description' => ''])->assertStatus(422);
});

it('is off without an AI key', function () {
    config(['rezlify.ai.gemini_key' => null]);

    improve()->assertStatus(503);
});
