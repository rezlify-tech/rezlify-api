<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Services\Transcribe\SpeechToText;
use App\Services\Transcribe\TextEditor;
use App\Support\SpokenCleanup;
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

/** A spoken-looking sermon of about 240 words. */
function tdText(): string
{
    $part = 'Okay. Okay. Okay. Abimelech said unto Isaac, go from horse. Huh? Because you are much mightier than we. Did it happen to Abraham? Huh? Are you following me? '
        .'The grace of God is the enablement of God in the life of a man. It is God working in us to produce results that other people cannot produce. Yes. Yes. '
        .'So take the next step today, however small, and let the one who called you carry the weight of it.';

    return trim(implode(' ', array_fill(0, 4, $part)));
}

function tdBook($t, ?string $text = null): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => $text ?? tdText()]]])->assertOk();

    return $id;
}

/** Answers like the writing service: the tidy returns what it was given (with one doubtful word marked), the outline starts chapters at 1 and 3. */
function tdFake(?Closure $tidy = null, ?string $outline = null): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => function ($request) use ($tidy, $outline) {
        $messages = $request['messages'];
        $system = $messages[0]['content'];
        $user = $messages[1]['content'];
        if (str_contains($system, 'Answer with JSON only')) {
            return Http::response(['choices' => [['message' => ['content' => $outline ?? '{"title":"Preparing for 2027","blurb":"A sermon on grace.","chapters":[{"start":1,"title":"Grace that holds"},{"start":3,"title":"The next step"}]}']]]]);
        }
        $out = $tidy ? $tidy($user) : preg_replace('/\b(Okay|Huh|Yes)\.?\??\s*/', '', str_replace('go from horse', '[[go from horse]]', $user));
        // two paragraphs per piece, so the book has several to start chapters at
        $mid = (int) (strlen($out) / 2);
        $cut = strpos($out, ' ', $mid) ?: $mid;

        return Http::response(['choices' => [['message' => ['content' => substr($out, 0, $cut)."\n\n".ltrim(substr($out, $cut))]]]]);
    }]);
}

it('tidies a book into a draft with chapters, marks doubtful words, and leaves the text alone until accepted', function () {
    tdFake();
    $id = tdBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBe('ready')->and($book->ai_progress)->toBe(100);
    expect($book->chapters[0]['title'])->toBe('Transcript'); // untouched

    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    expect($draft['chapters'])->toHaveCount(2)
        ->and($draft['chapters'][0]['title'])->toBe('Grace that holds')
        ->and($draft['chapters'][1]['title'])->toBe('The next step')
        ->and($draft['title'])->toBe('Preparing for 2027')
        ->and($draft['blurb'])->toBe('A sermon on grace.')
        ->and($draft['doubts'])->toBeGreaterThan(0)
        ->and($draft['words_after'])->toBeLessThan($draft['words_before'])
        ->and($draft['fallbacks'])->toBe(0)
        ->and($draft['samples'])->not->toBeEmpty()
        ->and(implode(' ', array_column($draft['chapters'], 'body')))->toContain('⟦go from horse⟧')->not->toContain('[[');
    Http::assertNotSent(fn ($r) => str_contains(json_encode($r['messages'] ?? []), 'Okay. Okay.'));
});

it('accepts the draft: chapters replace the text, the blurb fills an empty back cover, the title stays', function () {
    tdFake();
    $id = tdBook($this);
    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'light'])->assertStatus(202);

    $res = $this->postJson("/api/me/books/{$id}/tidy/accept")->assertOk();

    $book = SermonBook::findOrFail($id);
    expect($book->title)->toBe('Preparation')
        ->and($book->chapters)->toHaveCount(2)
        ->and($book->back['blurb'])->toBe('A sermon on grace.')
        ->and($book->ai_status)->toBeNull()->and($book->ai_draft)->toBeNull()
        ->and($res->json('data.tidy'))->toBeNull();
    $this->postJson("/api/me/books/{$id}/tidy/accept")->assertStatus(422);
});

it('lets the author keep their own text', function () {
    tdFake();
    $id = tdBook($this);
    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    $this->postJson("/api/me/books/{$id}/tidy/discard")->assertOk();

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBeNull()->and($book->chapters[0]['body'])->toBe(tdText());
    $this->getJson("/api/me/books/{$id}/tidy")->assertNotFound();
});

it('keeps the plain text for a piece the writing service mangled, and says so', function () {
    tdFake(fn (string $user) => 'x');
    $id = tdBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    expect($draft['fallbacks'])->toBeGreaterThan(0)->and($draft['chapters'])->not->toBeEmpty()
        ->and(implode(' ', array_column($draft['chapters'], 'body')))->toContain('Abimelech');
});

it('cuts chapters by length when the chapter plan is no good', function () {
    tdFake(null, 'sorry, no json here');
    $id = tdBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    expect($draft['chapters'][0]['title'])->toBe('Part 1')->and($draft['title'])->toBe('');
});

it('waits and tries again when the free service says it is busy', function () {
    tdFake();
    $inner = Http::getFacadeRoot();
    $n = 0;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => function ($request) use (&$n) {
        if ($n++ === 0) {
            return Http::response([], 429, ['retry-after' => '2']);
        }

        return Http::response(['choices' => [['message' => ['content' => str_contains($request['messages'][0]['content'], 'Answer with JSON only') ? '{"title":"T","blurb":"B","chapters":[{"start":1,"title":"A"},{"start":2,"title":"B"}]}' : "Some tidy words here.\n\nMore tidy words here."]]]]);
    }]);
    $id = tdBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    expect(SermonBook::findOrFail($id)->ai_status)->not->toBe('failed');
});

it('fails kindly when the writing service is down', function () {
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => Http::response(['error' => 'boom'], 500)]);
    $id = tdBook($this);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(202);

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBe('failed')->and($book->ai_error)->toBe('The text could not be tidied. Please try again.')->and($book->chapters[0]['body'])->toBe(tdText());
});

it('refuses when there is too little text, it is not switched on, or the book is not the person\'s', function () {
    tdFake();
    $short = tdBook($this, 'Just a few words.');
    $this->postJson("/api/me/books/{$short}/tidy", ['strength' => 'full'])->assertStatus(422);

    $id = tdBook($this);
    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'loud'])->assertStatus(422);

    config(['transcribe.groq.key' => '']);
    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertStatus(503);

    config(['transcribe.groq.key' => 'gsk_test']);
    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'full'])->assertNotFound();
    $this->getJson("/api/me/books/{$id}/tidy")->assertNotFound();
});

it('clears fillers and repeats without any AI, and calls to the audience only at full strength', function () {
    $t = 'Okay. Okay Okay. And they said, we saw the Lord was with you. Huh? Did it happen to Abraham? Huh? Are you following me? Amen. Yes. Yes. Now read verse 26. Now read verse 26.';

    expect(SpokenCleanup::clean($t, false))->toBe('And they said, we saw the Lord was with you. Did it happen to Abraham? Are you following me? Now read verse 26.')
        ->and(SpokenCleanup::clean($t, true))->toBe('And they said, we saw the Lord was with you. Did it happen to Abraham? Now read verse 26.');
});

it('cuts text into pieces at sentence ends', function () {
    $text = implode(' ', array_map(fn ($i) => "Sentence number {$i} is here now.", range(1, 40)));
    $pieces = SpokenCleanup::windows($text, 30);

    expect(count($pieces))->toBeGreaterThan(2)->and(implode(' ', $pieces))->toBe($text);
    foreach ($pieces as $p) {
        expect($p)->toEndWith('.');
    }
});
