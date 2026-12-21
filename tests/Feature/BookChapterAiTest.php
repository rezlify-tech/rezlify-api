<?php

use App\Models\User;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\ChapterPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function caWriter(string|Throwable $answer): void
{
    test()->mock(BookWriter::class, function ($m) use ($answer) {
        $call = $m->shouldReceive('chapterHelp');
        $answer instanceof Throwable ? $call->andThrow($answer) : $call->andReturn($answer);
    });
}

function caBody(int $words = 40): string
{
    return trim(str_repeat('Grace is a gift to the weary. ', (int) ceil($words / 6)));
}

it('writes a chapter from notes', function () {
    caWriter("First paragraph.\n\nSecond paragraph.");
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'write', 'title' => 'Grace', 'notes' => 'Grace is free', 'outline' => ['Grace', 'Faith'], 'position' => 1])
        ->assertOk()
        ->assertJsonPath('data.text', "First paragraph.\n\nSecond paragraph.");
});

it('reworks a chapter that already has text', function (string $mode) {
    caWriter('A better version of the chapter, written well and in full.');
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/chapter-ai', ['mode' => $mode, 'title' => 'Grace', 'body' => caBody()])
        ->assertOk()
        ->assertJsonPath('data.text', 'A better version of the chapter, written well and in full.');
})->with(['improve', 'shorten', 'clearer', 'scripture']);

it('needs text to rework and a title or notes to write', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'improve', 'body' => 'Too short.'])->assertStatus(422);
    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'write'])->assertStatus(422);
    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'rewrite everything', 'body' => caBody()])->assertStatus(422);
});

it('does not write what the AI refuses', function () {
    caWriter('REFUSE');
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'write', 'notes' => 'something harmful'])->assertStatus(422);
});

it('says so when the writing service fails', function () {
    caWriter(new TranscribeFailed('The free writing service is busy right now.'));
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'write', 'notes' => 'Grace'])->assertStatus(503);
});

it('needs a signed-in user', function () {
    $this->postJson('/api/me/books/chapter-ai', ['mode' => 'write', 'notes' => 'Grace'])->assertUnauthorized();
});

it('tells the AI what to keep and never to write Bible verses', function () {
    $system = ChapterPrompt::system('improve', 700);
    $user = ChapterPrompt::user('improve', ['book_title' => 'My book', 'outline' => ['One', 'Two'], 'position' => 2, 'title' => 'Two', 'body' => 'The text.']);

    expect($system)->toContain('never write out any Bible verse')->toContain('within 10%');
    expect($user)->toContain('2. Two   <- this chapter')->toContain('The text.');
    expect(ChapterPrompt::system('write', 900))->toContain('about 900 words');
});
