<?php

use App\Models\User;
use App\Support\BookVerses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('turns a marker into the verse as a quote paragraph', function () {
    $r = BookVerses::fill("He gave us grace. {{John 3:16}} And so we go.");

    expect($r['filled'])->toBe(1)
        ->and($r['text'])->toContain("\n\n> “For God so loved the world")
        ->and($r['text'])->toContain('— John 3:16 (KJV)')
        ->and($r['text'])->toContain("(KJV)\n\nAnd so we go.");
});

it('replaces the words of a quote that is already written with the King James text', function () {
    $r = BookVerses::fill("> “God loves everybody so much that he sent his boy.” — John 3:16 (KJV)");

    expect($r['checked'])->toBe(1)
        ->and($r['text'])->toContain('For God so loved the world')
        ->and($r['text'])->not->toContain('sent his boy');
});

it('keeps what it cannot find and says so', function () {
    $r = BookVerses::fill("> “Made up.” — Hezekiah 99:1 (KJV)\n\n{{Nowhere 1:1}}");

    expect($r['missing'])->toContain('Hezekiah 99:1')->toContain('Nowhere 1:1')
        ->and($r['text'])->toContain('> “Made up.” — Hezekiah 99:1 (KJV)')
        ->and($r['text'])->toContain('(Nowhere 1:1)');
});

it('works through the route for a signed-in person only', function () {
    $this->postJson('/api/me/books/verses', ['text' => '{{John 3:16}}'])->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/me/books/verses', ['text' => '{{John 3:16}}'])
        ->assertOk()
        ->assertJsonPath('data.filled', 1);
});
