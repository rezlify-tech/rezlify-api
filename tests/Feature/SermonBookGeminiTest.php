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
    config([
        'bookwriter.provider' => 'auto', 'bookwriter.gemini_model' => 'gemini-test-model', 'rezlify.ai.gemini_key' => 'gem_test',
        'transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.write_window_words' => 60,
    ]);
    Sanctum::actingAs(User::factory()->create());
    BookWriter::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    BookWriter::$sleeper = null;
});

function gmBook($t): int
{
    $part = 'Okay. Okay. Genesis 13 verse 6. The land was not able to bear them. Huh? Because their substance was great. Did it happen to Abraham? Are you following me? '
        .'The grace of God is the enablement of God in the life of a man. It is God working in us to produce results that other people cannot produce. Yes. Yes. '
        .'So take the next step today, however small, and let the one who called you carry the weight of it.';
    $id = $t->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => trim(implode(' ', array_fill(0, 4, $part)))]]])->assertOk();

    return $id;
}

/** Gemini-shaped answers: notes, a two-chapter plan, and a chapter with a Bible marker. */
function gmReply(HttpRequest $request): string
{
    $system = $request['systemInstruction']['parts'][0]['text'];
    if (str_contains($system, 'faithful notes')) {
        return 'The grace of God enables a man. Genesis 13:6 is read.';
    }
    if (str_contains($system, 'Answer with JSON only')) {
        return '{"title":"Not Bankrupt of Grace","subtitle":"Living by grace","blurb":"A book on grace.","chapters":[{"title":"The same grace","points":["God enables"],"sources":[1,2]},{"title":"The next step","points":["Take a step"],"sources":[3,4]}]}';
    }

    return "Grace is the enablement of God.\n\n{{Genesis 13:6}}\n\n### The next step\n\nTake the next step today, however small, and let the one who called you carry the weight of it. ".str_repeat('God works in you to produce results. ', 12);
}

function gmFake(?Closure $wrap = null): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['generativelanguage.googleapis.com/*' => function (HttpRequest $request) use ($wrap) {
        if ($wrap && ($early = $wrap($request))) {
            return $early;
        }

        return Http::response(['candidates' => [['content' => ['parts' => [['text' => 'thinking...', 'thought' => true], ['text' => gmReply($request)]]]]]]);
    }, 'api.groq.com/*' => Http::response([], 500)]);
}

it('writes the book with Gemini when its key is set, and never calls Groq', function () {
    gmFake();
    $t = $this;
    $id = gmBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);
    $plan = $t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data');
    $t->postJson("/api/me/books/{$id}/write/start", ['length' => 'fuller', 'chapters' => $plan['chapters']])->assertStatus(202);

    $draft = $t->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    expect($draft['chapters'])->toHaveCount(2)
        ->and($draft['chapters'][0]['body'])->toContain('for their substance was great')
        ->and($draft['chapters'][0]['body'])->not->toContain('thinking...');

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'models/gemini-test-model:generateContent') && $r->hasHeader('x-goog-api-key', 'gem_test'));
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'groq.com'));
    expect(SermonBook::findOrFail($id)->chapters[0]['title'])->toBe('Transcript');
});

it('waits and tries again when Gemini is busy, and drops the thinking setting if the model refuses it', function () {
    $busy = 1;
    $refused = 1;
    gmFake(function (HttpRequest $request) use (&$busy, &$refused) {
        if ($busy-- > 0) {
            return Http::response(['error' => ['code' => 429, 'details' => [['retryDelay' => '3s']]]], 429);
        }
        if (isset($request['generationConfig']['thinkingConfig']) && $refused-- > 0) {
            return Http::response(['error' => ['message' => 'thinking not supported']], 400);
        }

        return null;
    });
    $t = $this;
    $id = gmBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);
    $plan = $t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data');

    expect($plan['title'])->toBe('Not Bankrupt of Grace')->and($plan['chapters'])->toHaveCount(2);
});

it('falls back to Groq when there is no Gemini key or BOOK_WRITER is groq', function () {
    config(['rezlify.ai.gemini_key' => null]);
    expect(BookWriter::provider())->toBe('groq');

    config(['rezlify.ai.gemini_key' => 'gem_test', 'bookwriter.provider' => 'groq']);
    expect(BookWriter::provider())->toBe('groq');

    config(['bookwriter.provider' => 'auto']);
    expect(BookWriter::provider())->toBe('gemini')->and(BookWriter::enabled())->toBeTrue();
});
