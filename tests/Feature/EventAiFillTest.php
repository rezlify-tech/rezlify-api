<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function eaiAnswers(array $draft): void
{
    config(['eventai.groq_key' => null, 'rezlify.ai.provider' => 'claude', 'rezlify.ai.anthropic_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'input' => $draft]]])]);
}

it('drafts an event from words and drops what was never typed', function () {
    Sanctum::actingAs(User::factory()->create());
    eaiAnswers([
        'title' => 'Youth Summit', 'description' => 'A day for young people. Call 0803 123 4567.',
        'venue' => 'Invented Hall', 'city' => 'Akure', 'date' => '2030-01-01', 'time' => '10:00',
        'tickets' => [['name' => 'VIP', 'price_naira' => 9000]],
        'questions' => [['label' => 'Email', 'type' => 'text'], ['label' => 'Your BVN', 'type' => 'text'], ['label' => 'What do you hope to learn?', 'type' => 'long']],
    ]);

    $draft = $this->postJson('/api/me/event-ai-fill', ['kind' => 'event', 'words' => 'Youth leadership summit in Akure'])->assertOk()->json();

    expect($draft['data']['title'])->toBe('Youth Summit')
        ->and($draft['data']['city'])->toBe('Akure')
        ->and($draft['data'])->not->toHaveKey('venue')->not->toHaveKey('starts_at')
        ->and($draft['data']['description'])->not->toContain('0803')
        ->and($draft['data']['tickets'])->toBe([['name' => 'Regular', 'price_naira' => 0]])
        ->and($draft['data']['questions'])->toHaveCount(1)
        ->and($draft['remaining'])->toBe(4);

    $this->postJson('/api/me/events', $draft['data'])->assertCreated()->assertJsonPath('data.status', 'draft');
});

it('keeps a typed date and price, and stops after five a day', function () {
    Sanctum::actingAs(User::factory()->create());
    eaiAnswers(['title' => 'Dinner Night', 'description' => 'An evening together.', 'date' => '2030-03-02', 'time' => '18:00', 'tickets' => [['name' => 'Regular', 'price_naira' => 5000]]]);
    $words = ['kind' => 'event', 'words' => 'Dinner night, 2 March 2030 at 6pm, ticket 5,000'];

    $this->postJson('/api/me/event-ai-fill', $words)->assertOk()
        ->assertJsonPath('data.starts_at', '2030-03-02T18:00:00+01:00')
        ->assertJsonPath('data.tickets.0.price_naira', 5000);

    foreach (range(1, 4) as $n) {
        $this->postJson('/api/me/event-ai-fill', $words)->assertOk();
    }
    $this->travel(2)->minutes();
    $this->postJson('/api/me/event-ai-fill', $words)->assertStatus(429);
});

it('asks for a flyer or some words', function () {
    Sanctum::actingAs(User::factory()->create());
    eaiAnswers([]);

    $this->postJson('/api/me/event-ai-fill', ['kind' => 'event'])->assertStatus(422)->assertJsonValidationErrors('words');
});

it('uses Groq when there is a Groq key', function () {
    Sanctum::actingAs(User::factory()->create());
    config(['eventai.groq_key' => 'test-key']);
    Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['title' => 'Choir Night', 'description' => 'An evening of song.'])]]]])]);

    $this->postJson('/api/me/event-ai-fill', ['kind' => 'form', 'words' => 'Choir night sign up'])
        ->assertOk()->assertJsonPath('data.title', 'Choir Night');
});
