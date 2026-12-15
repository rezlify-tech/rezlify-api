<?php

use App\Jobs\PlanIdeaBook;
use App\Jobs\WriteSermonBook;
use App\Models\SermonBook;
use App\Models\Setting;
use App\Models\User;
use App\Services\Transcribe\BookWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** The writing service, pretended: it plans when asked to plan, writes a chapter otherwise, or refuses. */
function ibFake(bool $refuse = false): void
{
    config(['bookwriter.provider' => 'mistral', 'bookwriter.mistral_key' => 'test-key']);
    $GLOBALS['ib_refuse'] = $refuse;
    Http::fake(function (Request $request) {
        $refuse = (bool) ($GLOBALS['ib_refuse'] ?? false);
        $system = (string) ($request->data()['messages'][0]['content'] ?? '');
        if (str_contains($system, 'You plan a book')) {
            $content = $refuse
                ? json_encode(['refuse' => 'We cannot write a book on that.'])
                : json_encode([
                    'title' => 'Masters in the UK',
                    'subtitle' => 'A plan from first idea to arrival',
                    'blurb' => 'Everything you need to apply.',
                    'cast' => '',
                    'chapters' => [
                        ['title' => 'Choose your course', 'points' => ['Pick a subject', 'Compare universities']],
                        ['title' => 'Apply', 'points' => ['Documents']],
                        ['title' => 'Arrive', 'points' => []],
                    ],
                ]);
        } else {
            $content = "**Every** careful step matters.\n\n".trim(str_repeat('Every careful step matters when you are planning ahead. ', 120));
        }

        return Http::response(['choices' => [['message' => ['content' => $content]]]]);
    });
}

function ibStart(array $over = [])
{
    return test()->postJson('/api/me/books/ai', array_merge([
        'kind' => 'abroad',
        'idea' => 'How a Nigerian graduate can get a masters degree in the UK',
        'audience' => 'Nigerian graduates',
        'tone' => 'warm',
        'length' => 'standard',
    ], $over));
}

/** After the request the plan may already have run; if not, run it. */
function ibSettle(int $id): SermonBook
{
    $book = SermonBook::findOrFail($id);
    if ($book->ai_status === 'working' && $book->ai_draft === null) {
        (new PlanIdeaBook($id))->handle(app(BookWriter::class));
        $book = SermonBook::findOrFail($id);
    }

    return $book;
}

it('starts a book from an idea and plans its chapters', function () {
    Mail::fake();
    ibFake();
    Sanctum::actingAs(User::factory()->create());

    $id = (int) ibStart()->assertCreated()->json('data.id');
    $book = ibSettle($id);

    expect($book->ai_status)->toBe('ready')
        ->and($book->ai_draft['stage'])->toBe('outline')
        ->and($book->ai_draft['outline'])->toHaveCount(3)
        ->and($book->ai_draft['outline'][0]['sources'])->toBe([1])
        ->and($book->title)->toBe('Masters in the UK')
        ->and((bool) $book->getAttributes()['made_with_ai'])->toBeTrue();
});

it('keeps the title the author gave', function () {
    Mail::fake();
    ibFake();
    Sanctum::actingAs(User::factory()->create());

    $id = (int) ibStart(['title' => 'My UK Masters Plan'])->assertCreated()->json('data.id');

    expect(ibSettle($id)->title)->toBe('My UK Masters Plan');
});

it('writes every chapter of the plan in plain text', function () {
    Mail::fake();
    ibFake();
    Sanctum::actingAs(User::factory()->create());

    $id = (int) ibStart()->assertCreated()->json('data.id');
    $book = ibSettle($id);

    // What the "write it" step does after the author approves the plan.
    $book->ai_draft = array_merge($book->ai_draft, ['stage' => 'writing', 'scripture' => false, 'length' => 'fuller']);
    $book->ai_status = 'working';
    $book->save();
    (new WriteSermonBook($id))->handle(app(BookWriter::class));

    $book = SermonBook::findOrFail($id);
    expect($book->ai_status)->toBe('ready')
        ->and($book->ai_draft['chapters'])->toHaveCount(3)
        ->and($book->ai_draft['chapters'][0]['title'])->toBe('Choose your course')
        ->and($book->ai_draft['chapters'][0]['body'])->not->toContain('**')
        ->and($book->ai_draft['chapters'][0]['body'])->toContain('Every careful step matters');
});

it('says so when the idea is one it will not write', function () {
    Mail::fake();
    ibFake(refuse: true);
    Sanctum::actingAs(User::factory()->create());

    $id = (int) ibStart()->assertCreated()->json('data.id');
    $book = ibSettle($id);

    expect($book->ai_status)->toBe('failed')->and($book->ai_error)->toContain('cannot write a book');
});

it('plans again after a failure', function () {
    Mail::fake();
    ibFake(refuse: true);
    Sanctum::actingAs(User::factory()->create());

    $id = (int) ibStart()->assertCreated()->json('data.id');
    expect(ibSettle($id)->ai_status)->toBe('failed');

    ibFake();
    test()->postJson("/api/me/books/{$id}/ai/replan")->assertStatus(202);

    expect(ibSettle($id)->ai_status)->toBe('ready');
});

it('does not plan again over a finished book or a stranger\'s book', function () {
    Mail::fake();
    ibFake();
    Sanctum::actingAs(User::factory()->create());
    $id = (int) ibStart()->assertCreated()->json('data.id');
    $book = ibSettle($id);
    $book->ai_draft = ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Text']], 'strength' => 'book'];
    $book->save();

    test()->postJson("/api/me/books/{$id}/ai/replan")->assertStatus(422);

    Sanctum::actingAs(User::factory()->create());
    test()->postJson("/api/me/books/{$id}/ai/replan")->assertNotFound();
});

it('limits how many AI books a person can start in a day', function () {
    Mail::fake();
    ibFake();
    Setting::set('book_ai_daily_person', 2);
    Sanctum::actingAs(User::factory()->create());

    ibStart()->assertCreated();
    ibStart()->assertCreated();
    ibStart()->assertStatus(422)->assertJsonValidationErrors(['idea']);
});

it('needs a signed-in person, a known kind and an idea', function () {
    Mail::fake();
    ibFake();
    ibStart()->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    ibStart(['kind' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
    ibStart(['idea' => 'short'])->assertStatus(422)->assertJsonValidationErrors(['idea']);
});

it('can be switched off, or limited for the whole site, from the settings', function () {
    Mail::fake();
    ibFake();
    Sanctum::actingAs(User::factory()->create());

    Setting::set('book_ai_daily_person', 0);
    ibStart()->assertStatus(503);

    Setting::set('book_ai_daily_person', 5);
    Setting::set('book_ai_daily_all', 1);
    ibStart()->assertCreated();
    ibStart()->assertStatus(422)->assertJsonValidationErrors(['idea']);
});
