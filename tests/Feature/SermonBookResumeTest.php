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
    config(['bookwriter.provider' => 'groq', 'transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1', 'transcribe.write_window_words' => 60]);
    Sanctum::actingAs(User::factory()->create());
    BookWriter::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    BookWriter::$sleeper = null;
});

/** The writing service answers, except that the second chapter is refused while $state['fail'] is on. */
function rsFake(array &$state): void
{
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => function (HttpRequest $request) use (&$state) {
        $system = $request['messages'][0]['content'];
        $user = $request['messages'][1]['content'];
        if (str_contains($system, 'faithful notes')) {
            $text = 'The grace of God enables a man.';
        } elseif (str_contains($system, 'Answer with JSON only')) {
            $text = '{"title":"Grace","subtitle":"","blurb":"","chapters":[{"title":"The same grace","points":[],"sources":[1,2]},{"title":"The next step","points":[],"sources":[3,4]}]}';
        } else {
            if (str_contains($system, 'You are writing one chapter') && ! empty($state['fail']) && str_contains($user, 'Chapter title: The next step')) {
                return Http::response(['error' => ['message' => 'Rate limit reached']], 429, ['retry-after' => '1']);
            }
            $text = "Grace is the enablement of God in you.\n\n### The next step\n\nTake the next step today, however small, and let the one who called you carry the weight of it. ".str_repeat('God works in you to produce results. ', 12);
        }

        return Http::response(['choices' => [['message' => ['content' => $text]]]]);
    }]);
}

function rsBook($t): int
{
    $part = 'Okay. Okay. Genesis 13 verse 6. The land was not able to bear them. Huh? Because their substance was great. Did it happen to Abraham? Are you following me? '
        .'The grace of God is the enablement of God in the life of a man. It is God working in us to produce results that other people cannot produce. Yes. Yes. '
        .'So take the next step today, however small, and let the one who called you carry the weight of it.';
    $id = $t->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'Transcript', 'body' => trim(implode(' ', array_fill(0, 4, $part)))]]])->assertOk();

    return $id;
}

function rsChapterCalls(): int
{
    return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]['messages'][0]['content'], 'You are writing one chapter'))->count();
}

it('keeps the chapters already written when the service stops, and carries on from there', function () {
    $state = ['fail' => true];
    rsFake($state);
    $id = rsBook($this);

    $this->postJson("/api/me/books/{$id}/write/plan")->assertStatus(202);
    $plan = $this->getJson("/api/me/books/{$id}/write")->assertOk()->json('data');
    $this->postJson("/api/me/books/{$id}/write/start", ['length' => 'fuller', 'chapters' => $plan['chapters']])->assertStatus(202);

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBe('failed')
        ->and($book->ai_draft['done'])->toHaveCount(1)
        ->and($book->ai_draft['done'][0]['title'])->toBe('The same grace');

    // The service is back: trying again writes only the chapter that was missing.
    $state['fail'] = false;
    Http::swap(new \Illuminate\Http\Client\Factory());
    rsFake($state);
    $this->postJson("/api/me/books/{$id}/write/retry")->assertStatus(202);

    $book->refresh();
    expect($book->ai_status)->toBe('ready')->and($book->ai_progress)->toBe(100);
    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');
    expect($draft['chapters'])->toHaveCount(2)
        ->and($draft['chapters'][0]['title'])->toBe('The same grace')
        ->and($draft['chapters'][1]['title'])->toBe('The next step');
    expect(rsChapterCalls())->toBe(1);
});

it('only carries on a book that stopped part-way', function () {
    $state = ['fail' => false];
    rsFake($state);
    $id = rsBook($this);

    $this->postJson("/api/me/books/{$id}/write/retry")->assertStatus(422);
});

it('keeps each request to the free plan inside its per-minute size', function () {
    $state = ['fail' => false];
    rsFake($state);
    (new BookWriter())->chapter('Title', [], str_repeat('word ', 4000), 1400, false);

    $sent = collect(Http::recorded())->map(fn ($p) => $p[0])->last();
    $prompt = (int) ceil((strlen($sent['messages'][0]['content']) + strlen($sent['messages'][1]['content'])) / 3.2);
    expect($prompt + $sent['max_completion_tokens'])->toBeLessThanOrEqual(7400 + 700);
});
