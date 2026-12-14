<?php

use App\Models\User;
use App\Services\Transcribe\BookWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'bookwriter.provider' => 'mistral', 'bookwriter.mistral_key' => 'mis_test', 'bookwriter.mistral_model' => 'mistral-test-model',
        'rezlify.ai.gemini_key' => 'gem_test', 'transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.write_window_words' => 60,
    ]);
    Sanctum::actingAs(User::factory()->create());
    BookWriter::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    BookWriter::$sleeper = null;
});

function msBook($t): int
{
    $part = 'Okay. Genesis 13 verse 6. The land was not able to bear them. Because their substance was great. Did it happen to Abraham? '
        .'The grace of God is the enablement of God in the life of a man. So take the next step today, however small, and let the one who called you carry the weight of it.';
    $id = $t->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => trim(implode(' ', array_fill(0, 4, $part)))]]])->assertOk();

    return $id;
}

function msFake(?Closure $wrap = null): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.mistral.ai/*' => function (HttpRequest $request) use ($wrap) {
        if ($wrap && ($early = $wrap($request))) {
            return $early;
        }
        $system = $request['messages'][0]['content'];
        $text = str_contains($system, 'Answer with JSON only')
            ? '{"title":"Not Bankrupt of Grace","subtitle":"Living by grace","blurb":"A book on grace.","chapters":[{"title":"The same grace","points":["God enables"],"sources":[1,2]},{"title":"The next step","points":["Take a step"],"sources":[3,4]}]}'
            : 'The grace of God is the enablement of God.';

        return Http::response(['choices' => [['message' => ['content' => $text]]]]);
    }, 'generativelanguage.googleapis.com/*' => Http::response([], 500), 'api.groq.com/*' => Http::response([], 500)]);
}

it('plans the book with Mistral and calls neither Gemini nor Groq', function () {
    msFake();
    $t = $this;
    $id = msBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);
    $plan = $t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data');

    expect($plan['title'])->toBe('Not Bankrupt of Grace')->and($plan['chapters'])->toHaveCount(2);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.mistral.ai/v1/chat/completions') && $r['model'] === 'mistral-test-model' && $r->hasHeader('Authorization', 'Bearer mis_test'));
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'groq.com') || str_contains($r->url(), 'googleapis.com'));
});

it('waits and tries again when Mistral is busy', function () {
    $busy = 2;
    msFake(function () use (&$busy) {
        return $busy-- > 0 ? Http::response(['message' => 'rate limited'], 429, ['retry-after' => '2']) : null;
    });
    $t = $this;
    $id = msBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);

    expect($t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data.chapters'))->toHaveCount(2);
});

it('only uses Mistral when asked for and a key is set', function () {
    expect(BookWriter::provider())->toBe('mistral')->and(BookWriter::enabled())->toBeTrue();

    config(['bookwriter.mistral_key' => null]);
    expect(BookWriter::provider())->toBe('groq');

    config(['bookwriter.mistral_key' => 'mis_test', 'bookwriter.provider' => 'auto']);
    expect(BookWriter::provider())->toBe('gemini');
});
