<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Services\Transcribe\TextEditor;
use App\Support\Bible;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1', 'transcribe.tidy_window_words' => 60]);
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    TextEditor::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    TextEditor::$sleeper = null;
});

function bbText(): string
{
    $part = 'Okay. Open your Bible to Genesis chapter one and verse one. Huh? Because the beginning tells us who is in charge of everything we see around us today. '
        .'The grace of God is the enablement of God in the life of a man. It is God working in us to produce results that other people cannot produce. Yes. '
        .'So take the next step today, however small, and let the one who called you carry the weight of it.';

    return trim(implode(' ', array_fill(0, 4, $part)));
}

function bbBook($t): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Beginnings'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => bbText()]], 'settings' => ['kind' => 'sermon']])->assertOk();

    return $id;
}

/** Answers like the writing service: the tidied piece plus a marker where the preacher read a passage. Records the rules it was given. */
function bbFake(string $marker, array &$rules): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => function ($request) use ($marker, &$rules) {
        $system = $request['messages'][0]['content'];
        $user = $request['messages'][1]['content'];
        if (str_contains($system, 'Answer with JSON only')) {
            return Http::response(['choices' => [['message' => ['content' => '{"title":"Beginnings","blurb":"A sermon.","chapters":[{"start":1,"title":"One"}]}']]]]);
        }
        $rules[] = $system;

        return Http::response(['choices' => [['message' => ['content' => trim(preg_replace('/\b(Okay|Huh|Yes)\.?\??\s*/', '', $user))."\n\n{$marker}\n\nThen the preacher went on."]]]]);
    }]);
}

it('finds real passages and refuses made-up ones', function () {
    expect(Bible::lookup('Genesis 1:1')['text'])->toBe('In the beginning God created the heaven and the earth.');
    expect(Bible::lookup('John 3:16')['text'])->toStartWith('For God so loved the world')
        ->and(Bible::lookup('1 Cor 13:4-7')['label'])->toBe('1 Corinthians 13:4-7')
        ->and(Bible::lookup('Psalm 23')['label'])->toBe('Psalm 23')
        ->and(Bible::lookup('Jude 3')['label'])->toBe('Jude 3')
        ->and(Bible::lookup('John 3:99'))->toBeNull()
        ->and(Bible::lookup('Hezekiah 1:1'))->toBeNull()
        ->and(Bible::lookup('Psalm 119'))->toBeNull(); // too long to put in a book
});

it('puts the King James words in place of a marker, and keeps the pointer when the passage is not real', function () {
    $out = Bible::expand("He said open.\n\n{{Genesis 1:1}}\n\nAnd {{Nowhere 9:9}} again.");

    expect($out['added'])->toBe(1)
        ->and($out['text'])->toContain('“In the beginning God created the heaven and the earth.” — Genesis 1:1 (KJV)')
        ->and($out['text'])->toContain('(Nowhere 9:9)')
        ->and($out['text'])->not->toContain('{{');
});

it('puts the passages the preacher opens into the draft, using our text and not the writing model\'s', function () {
    $rules = [];
    bbFake('{{Genesis 1:1}}', $rules);
    $id = bbBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full', 'scripture' => true])->assertStatus(202);

    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    $body = implode("\n\n", array_column($draft['chapters'], 'body'));
    expect($draft['scriptures'])->toBeGreaterThan(0)
        ->and($body)->toContain('— Genesis 1:1 (KJV)')
        ->and($body)->toContain('In the beginning God created the heaven and the earth.')
        ->and($body)->not->toContain('{{');
    expect($rules[0])->toContain('NEVER write out any Bible verse yourself');
});

it('leaves the Scripture out unless it is asked for', function () {
    $rules = [];
    bbFake('{{Genesis 1:1}}', $rules);
    $id = bbBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    expect($rules[0])->not->toContain('NEVER write out any Bible verse');
    expect(SermonBook::findOrFail($id)->ai_draft['scriptures'])->toBe(0);
});

it('does not put in Bible passages for a book that is not a sermon book', function () {
    $rules = [];
    bbFake('{{Genesis 1:1}}', $rules);
    $id = bbBook($this);
    $this->patchJson("/api/me/books/{$id}", ['settings' => ['kind' => 'memoir']])->assertOk();

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full', 'scripture' => true])->assertStatus(202);

    expect($rules[0])->not->toContain('NEVER write out any Bible verse');
});
