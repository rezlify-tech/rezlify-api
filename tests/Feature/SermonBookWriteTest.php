<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Services\Transcribe\BookWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1', 'transcribe.write_window_words' => 60]);
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    BookWriter::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    BookWriter::$sleeper = null;
});

/** A spoken-looking sermon of about 240 words. */
function wrText(): string
{
    $part = 'Okay. Okay. Genesis 13 verse 6. The land was not able to bear them. Huh? Because their substance was great. Did it happen to Abraham? Are you following me? '
        .'The grace of God is the enablement of God in the life of a man. It is God working in us to produce results that other people cannot produce. Yes. Yes. '
        .'So take the next step today, however small, and let the one who called you carry the weight of it.';

    return trim(implode(' ', array_fill(0, 4, $part)));
}

function wrBook($t): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => wrText()]]])->assertOk();

    return $id;
}

/** Answers like the writing service: notes for each part, a plan with two chapters, and a chapter with one Bible marker and one doubtful word. */
function wrFake(): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => function (HttpRequest $request) {
        $system = $request['messages'][0]['content'];
        if (str_contains($system, 'faithful notes')) {
            $text = 'The grace of God enables a man. Genesis 13:6 is read.';
        } elseif (str_contains($system, 'Answer with JSON only')) {
            $text = '{"title":"Not Bankrupt of Grace","subtitle":"Living by grace","blurb":"A book on grace.","chapters":[{"title":"The same grace","points":["God enables"],"sources":[1,2]},{"title":"The next step","points":["Take a step"],"sources":[3,4]}]}';
        } else {
            $text = "Grace is the enablement of God. You are [[hold]] by it.\n\n{{Genesis 13:6}}\n\n### The next step\n\nTake the next step today, however small, and let the one who called you carry the weight of it. "
                .str_repeat('God works in you to produce results. ', 12);
        }

        return Http::response(['choices' => [['message' => ['content' => $text]]]]);
    }]);
}

function wrPlan($t, int $id): array
{
    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);

    return $t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data');
}

it('makes a chapter plan the author can look at, and does not let it be accepted as the book', function () {
    wrFake();
    $id = wrBook($this);

    $plan = wrPlan($this, $id);

    expect($plan['title'])->toBe('Not Bankrupt of Grace')
        ->and($plan['subtitle'])->toBe('Living by grace')
        ->and($plan['chapters'])->toHaveCount(2)
        ->and($plan['chapters'][0]['title'])->toBe('The same grace')
        ->and($plan['chapters'][0]['sources'])->toBe([1, 2])
        ->and($plan['parts'])->toBeGreaterThanOrEqual(4);

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBe('ready')->and($book->chapters[0]['title'])->toBe('Transcript');
    $this->postJson("/api/me/books/{$id}/tidy/accept")->assertStatus(422);
});

it('writes the approved chapters, puts in the King James words, and leaves the text alone until accepted', function () {
    wrFake();
    $id = wrBook($this);
    $plan = wrPlan($this, $id);

    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'fuller', 'chapters' => $plan['chapters']])->assertStatus(202);

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBe('ready')->and($book->ai_progress)->toBe(100)->and($book->chapters[0]['title'])->toBe('Transcript');

    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    expect($draft['chapters'])->toHaveCount(2)
        ->and($draft['chapters'][0]['title'])->toBe('The same grace')
        ->and($draft['chapters'][0]['body'])->toContain('for their substance was great')
        ->and($draft['chapters'][0]['body'])->toContain('### The next step')
        ->and($draft['chapters'][0]['body'])->toContain('⟦hold⟧')
        ->and($draft['title'])->toBe('Not Bankrupt of Grace')
        ->and($draft['scriptures'])->toBe(2)
        ->and($draft['doubts'])->toBeGreaterThan(0);

    $this->postJson("/api/me/books/{$id}/tidy/accept")->assertOk();
    $book->refresh();
    expect($book->chapters)->toHaveCount(2)->and($book->chapters[1]['title'])->toBe('The next step')->and($book->title)->toBe('Preparation');
});

it('only lets the writer add verses of its own when the author turns that on, and aims for the chosen length', function () {
    wrFake();
    $id = wrBook($this);
    $plan = wrPlan($this, $id);

    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'shorter', 'chapters' => $plan['chapters']])->assertStatus(202);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r['messages'][0]['content'], 'Do not add any passage the preacher did not read')
        && ! str_contains($r['messages'][0]['content'], 'supporting passages'));
    $short = collect(Http::recorded())->map(fn ($p) => $p[0]['messages'][0]['content'])->first(fn ($s) => str_contains($s, 'one chapter of a printed'));

    $this->postJson("/api/me/books/{$id}/tidy/discard")->assertOk();
    wrFake();
    $plan = wrPlan($this, $id);
    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'fuller', 'scripture' => true, 'chapters' => $plan['chapters']])->assertStatus(202);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r['messages'][0]['content'], 'supporting passages'));
    $full = collect(Http::recorded())->map(fn ($p) => $p[0]['messages'][0]['content'])->first(fn ($s) => str_contains($s, 'one chapter of a printed'));

    preg_match('/Write about (\d+) words/', (string) $short, $a);
    preg_match('/Write about (\d+) words/', (string) $full, $b);
    expect((int) $b[1])->toBeGreaterThan((int) $a[1]);
});

it('refuses to start without a plan, or with a chapter that points at a part that does not exist', function () {
    wrFake();
    $id = wrBook($this);
    $chapters = [['title' => 'One', 'points' => [], 'sources' => [1]]];

    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'fuller', 'chapters' => $chapters])->assertStatus(422);

    wrPlan($this, $id);
    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'fuller', 'chapters' => [['title' => 'One', 'points' => [], 'sources' => [99]]]])->assertStatus(422);
    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'long', 'chapters' => $chapters])->assertStatus(422);
});

it('does not plan a book with too little text, and keeps other people out', function () {
    wrFake();
    $id = $this->postJson('/api/me/books', ['title' => 'Short'])->assertCreated()->json('data.id');
    $this->postJson("/api/me/books/{$id}/write/plan")->assertStatus(422);

    $own = wrBook($this);
    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/me/books/{$own}/write/plan")->assertNotFound();
    $this->getJson("/api/me/books/{$own}/write")->assertNotFound();
});
