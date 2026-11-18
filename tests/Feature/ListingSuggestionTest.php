<?php

use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.ai.provider' => 'claude', 'rezlify.ai.anthropic_key' => 'test-key', 'rezlify.ai.suggestions_per_day' => 2]);
    Sanctum::actingAs(User::factory()->create());
});

function claudeSays(array $input): void
{
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'tool_use', 'name' => 'fill_ad', 'input' => $input]],
    ])]);
}

function suggest(): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/listings/suggest', [
        'photos' => [UploadedFile::fake()->image('phone.jpg', 800, 1000)],
    ], ['Accept' => 'application/json']);
}

it('turns a photo into a draft ad, keeping only valid categories and options', function () {
    claudeSays([
        'is_sellable_item' => true,
        'category' => 'mobile-phones',
        'title' => 'Apple iPhone 13 Pro, Sierra Blue',
        'description' => 'iPhone 13 Pro in blue. Screen and back look clean. Comes with the box. Visit http://scam.example now.',
        'condition' => 'foreign_used',
        'details' => ['brand' => 'apple', 'storage' => '999TB', 'made_up_field' => 'x'],
    ]);

    $res = suggest()->assertOk();

    expect($res->json('data.category'))->toBe('mobile-phones')
        ->and($res->json('data.rootCategory'))->toBe('phones-tablets')
        ->and($res->json('data.title'))->toBe('Apple iPhone 13 Pro, Sierra Blue')
        ->and($res->json('data.description'))->not->toContain('http')
        ->and($res->json('data.condition'))->toBe('foreign_used')
        ->and($res->json('data.specs'))->toBe(['brand' => 'Apple']); // case fixed; bad storage and unknown field dropped

    Http::assertSent(fn ($req) => $req->hasHeader('x-api-key', 'test-key')
        && $req['tool_choice']['name'] === 'fill_ad');
});

it("says so when the photo isn't something to sell", function () {
    claudeSays(['is_sellable_item' => false]);

    suggest()->assertStatus(422);
});

it('rejects made-up categories', function () {
    claudeSays(['is_sellable_item' => true, 'category' => 'spaceships', 'title' => 'A rocket']);

    suggest()->assertStatus(422);
});

it('has a daily limit per seller', function () {
    claudeSays(['is_sellable_item' => false]);

    suggest();
    suggest();
    suggest()->assertStatus(429);
});

it("is switched off when there's no API key", function () {
    config(['rezlify.ai.anthropic_key' => null]);

    suggest()->assertStatus(503);
});

it('works with Gemini', function () {
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key']);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'fill_ad', 'args' => [
            'is_sellable_item' => true,
            'category' => 'mens-fashion',
            'title' => 'White Nike Air Force 1 sneakers',
            'details' => [['key' => 'type', 'value' => 'Shoes'], ['key' => 'shoe_style', 'value' => 'Sneakers'], ['key' => 'colour', 'value' => 'White']],
        ]]]]]]],
    ])]);

    $res = suggest()->assertOk();

    expect($res->json('data.category'))->toBe('mens-fashion')
        ->and($res->json('data.specs'))->toBe(['type' => 'Shoes', 'shoe_style' => 'Sneakers', 'colour' => 'White']);
    Http::assertSent(fn ($req) => $req->hasHeader('x-goog-api-key', 'g-key') && str_contains($req->url(), 'gemini-3-flash-preview'));
});

it('works with OpenAI', function () {
    config(['rezlify.ai.provider' => 'openai', 'rezlify.ai.openai_key' => 'o-key', 'rezlify.ai.model' => 'gpt-test']);
    Http::fake(['api.openai.com/*' => Http::response([
        'choices' => [['message' => ['tool_calls' => [['function' => ['name' => 'fill_ad', 'arguments' => json_encode([
            'is_sellable_item' => true,
            'category' => 'mobile-phones',
            'title' => 'Samsung Galaxy S21, grey',
            'details' => [['key' => 'brand', 'value' => 'Samsung']],
        ])]]]]]],
    ])]);

    $res = suggest()->assertOk();

    expect($res->json('data.specs'))->toBe(['brand' => 'Samsung']);
    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer o-key') && $req['model'] === 'gpt-test');
});

it("is off when the chosen provider has no key", function () {
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => null]);

    suggest()->assertStatus(503);
    $this->getJson('/api/features')->assertJsonPath('photoFill', false);
});
