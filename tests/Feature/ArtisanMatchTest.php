<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function geminiPicks(array $args): void
{
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'pick_trades', 'args' => $args]]]]]],
    ])]);
}

function aiOn(): void
{
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key']);
}

function aiOff(): void
{
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => null, 'rezlify.ai.anthropic_key' => null, 'rezlify.ai.openai_key' => null]);
}

it('matches everyday words when AI is off', function () {
    aiOff();

    $this->postJson('/api/artisans/match', ['text' => "My generator won't start since yesterday"])
        ->assertOk()
        ->assertJsonPath('data.via', 'words')
        ->assertJsonPath('data.trades.0.slug', 'generator-repair')
        ->assertJsonPath('data.trades.0.name', 'Generator repair')
        ->assertJsonPath('data.note', null);
});

it('finds a tailor for a gown', function () {
    aiOff();

    $this->postJson('/api/artisans/match', ['text' => 'I need a gown for my sister wedding'])
        ->assertOk()
        ->assertJsonPath('data.trades.0.slug', 'tailor');
});

it('returns no trades when nothing fits', function () {
    aiOff();

    $this->postJson('/api/artisans/match', ['text' => 'hello there friend'])
        ->assertOk()
        ->assertJsonCount(0, 'data.trades');
});

it('uses AI picks, drops unknown trades and cleans the note', function () {
    aiOn();
    geminiPicks([
        'trades' => [
            ['slug' => 'generator-repair', 'why' => 'Fixes generators that will not start'],
            ['slug' => 'rocket-science', 'why' => 'Not a trade'],
            ['slug' => 'generator-repair', 'why' => 'Duplicate'],
            ['slug' => 'electrician', 'why' => 'If the fault is in the wiring'],
        ],
        'note' => 'My petrol generator will not start since yesterday. Call me on 08031234567.',
    ]);

    $res = $this->postJson('/api/artisans/match', ['text' => "my gen no gree start"])
        ->assertOk()
        ->assertJsonPath('data.via', 'ai')
        ->assertJsonCount(2, 'data.trades')
        ->assertJsonPath('data.trades.0.slug', 'generator-repair')
        ->assertJsonPath('data.trades.1.slug', 'electrician');

    expect($res->json('data.note'))->toContain('will not start')->not->toContain('08031234567');
});

it('falls back to words when the AI fails', function () {
    aiOn();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('down', 500)]);

    $this->postJson('/api/artisans/match', ['text' => 'my generator will not start'])
        ->assertOk()
        ->assertJsonPath('data.via', 'words')
        ->assertJsonPath('data.trades.0.slug', 'generator-repair');
});

it('stops using AI past the daily limit for a person', function () {
    aiOn();
    config(['rezlify.ai.artisan_matches_per_day' => 1]);
    geminiPicks(['trades' => [['slug' => 'plumber', 'why' => 'Leaks']], 'note' => 'My kitchen sink is leaking badly.']);
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/artisans/match', ['text' => 'my sink is leaking'])->assertJsonPath('data.via', 'ai');
    $this->postJson('/api/artisans/match', ['text' => 'my generator will not start'])
        ->assertOk()
        ->assertJsonPath('data.via', 'words')
        ->assertJsonPath('data.trades.0.slug', 'generator-repair');

    Http::assertSentCount(1);
    RateLimiter::clear("artisan-match:{$user->id}");
});

it('checks what was typed', function () {
    $this->postJson('/api/artisans/match', ['text' => ''])->assertJsonValidationErrors('text');
    $this->postJson('/api/artisans/match', ['text' => 'ab'])->assertJsonValidationErrors('text');
    $this->postJson('/api/artisans/match', ['text' => str_repeat('a', 601)])->assertJsonValidationErrors('text');
});
