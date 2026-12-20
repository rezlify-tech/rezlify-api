<?php

use App\Models\User;
use App\Support\BookArrange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function arFake(array|string $answer, int $status = 200): void
{
    config(['transcribe.groq' => ['key' => 'k', 'base_url' => 'https://groq.test/v1', 'chat_model' => 'm']]);
    Http::fake(['groq.test/*' => Http::response(
        $status === 200 ? ['choices' => [['message' => ['content' => is_array($answer) ? json_encode($answer) : $answer]]]] : ['error' => 'x'],
        $status,
    )]);
}

function arText(): string
{
    return "Chapter 1\n\nIt began in Lagos. We walked home.\n\nThe rain fell hard.\n\nChapter 2\n\nA new day came.\n\nWe went out and the sun shone.";
}

it('cuts the book where the AI says and keeps every word', function () {
    arFake(['chapters' => [['start' => 1, 'title' => 'Beginnings'], ['start' => 4, 'title' => 'A new day']]]);
    Sanctum::actingAs(User::factory()->create());

    $res = $this->postJson('/api/me/books/arrange', ['text' => arText()])->assertOk();

    expect($res->json('data.chapters'))->toBe([
        ['title' => 'Chapter 1', 'body' => "It began in Lagos. We walked home.\n\nThe rain fell hard."],
        ['title' => 'Chapter 2', 'body' => "A new day came.\n\nWe went out and the sun shone."],
    ]);
});

it('takes the heading with the chapter when the AI points one line late', function () {
    arFake(['chapters' => [['start' => 2, 'title' => 'One'], ['start' => 5, 'title' => 'Two']]]);
    Sanctum::actingAs(User::factory()->create());

    $res = $this->postJson('/api/me/books/arrange', ['text' => arText()])->assertOk();

    expect($res->json('data.chapters.1.title'))->toBe('Chapter 2');
    expect($res->json('data.chapters.0.body'))->not->toContain('Chapter 2');
});

it('says nothing was found when the AI gives no usable chapters', function () {
    arFake('I could not tell.');
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/arrange', ['text' => arText()])->assertOk()->assertJsonPath('data.chapters', []);
});

it('answers kindly when the writing service is down', function () {
    arFake('x', 500);
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/arrange', ['text' => arText()])->assertStatus(503);
});

it('needs a signed-in user', function () {
    $this->postJson('/api/me/books/arrange', ['text' => arText()])->assertUnauthorized();
});

it('shows the AI only a small part of a long book', function () {
    $long = [];
    for ($i = 0; $i < 600; $i++) {
        $long[] = $i % 50 === 0 ? 'Chapter '.($i / 50 + 1) : str_repeat('word ', 40);
    }

    $lines = BookArrange::lines($long);

    expect(count($lines))->toBeLessThanOrEqual(BookArrange::MAX_LINES)->and(array_key_exists(1, $lines))->toBeTrue();
});
