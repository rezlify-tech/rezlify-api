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
        'bookwriter.provider' => 'auto', 'rezlify.ai.gemini_key' => 'gem_test',
        'transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.write_window_words' => 60,
    ]);
    Sanctum::actingAs(User::factory()->create());
    BookWriter::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    BookWriter::$sleeper = null;
});

function fbBook($t): int
{
    $part = 'Okay. Genesis 13 verse 6. The land was not able to bear them. Because their substance was great. Did it happen to Abraham? '
        .'The grace of God is the enablement of God in the life of a man. So take the next step today, however small, and let the one who called you carry the weight of it.';
    $id = $t->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => trim(implode(' ', array_fill(0, 4, $part)))]]])->assertOk();

    return $id;
}

function fbFake($geminiAnswer): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        'generativelanguage.googleapis.com/*' => $geminiAnswer,
        'api.groq.com/*' => function (HttpRequest $request) {
            $system = $request['messages'][0]['content'];
            $text = str_contains($system, 'Answer with JSON only')
                ? '{"title":"Not Bankrupt of Grace","subtitle":"Living by grace","blurb":"A book on grace.","chapters":[{"title":"The same grace","points":["God enables"],"sources":[1,2]},{"title":"The next step","points":["Take a step"],"sources":[3,4]}]}'
                : 'The grace of God is the enablement of God.';

            return Http::response(['choices' => [['message' => ['content' => $text]]]]);
        },
    ]);
}

it('lets Groq write the request when Gemini stays overloaded', function () {
    fbFake(Http::response(['error' => ['code' => 503, 'message' => 'The model is overloaded.']], 503));
    $t = $this;
    $id = fbBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);

    expect($t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data.chapters'))->toHaveCount(2);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.groq.com'));
});

it('goes to Groq at once when Gemini has used up its daily free requests', function () {
    fbFake(Http::response(['error' => ['code' => 429, 'message' => 'Quota exceeded', 'details' => [['violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier']]]]]], 429));
    $t = $this;
    $id = fbBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);

    expect($t->getJson("/api/me/books/{$id}/write")->assertOk()->json('data.chapters'))->toHaveCount(2);
    $gemini = Http::recorded(fn ($request) => str_contains($request->url(), 'googleapis.com'))->count();
    $groq = Http::recorded(fn ($request) => str_contains($request->url(), 'api.groq.com'))->count();
    expect($groq)->toBeGreaterThan(0)->and($gemini)->toBe($groq);
});

it('does not fall back when Gemini is set up wrongly', function () {
    fbFake(Http::response(['error' => ['code' => 403, 'message' => 'API key not valid']], 403));
    $t = $this;
    $id = fbBook($t);

    $t->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);

    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.groq.com'));
});
