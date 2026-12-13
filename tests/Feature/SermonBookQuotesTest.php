<?php

use App\Models\User;
use App\Services\Transcribe\TextEditor;
use App\Support\PullQuotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['transcribe.driver' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1', 'transcribe.tidy_window_words' => 60]);
    Sanctum::actingAs(User::factory()->create());
    TextEditor::$sleeper = fn (int $s) => null;
});

afterEach(function () {
    TextEditor::$sleeper = null;
});

it('keeps only quotes that are really in the text, as paragraphs of their own', function () {
    $out = PullQuotes::apply("Grace is a gift we never earned. We walk because it was laid for us.\n<<<We walk because it was laid for us.>>>\n\nSecond part about the road ahead.\n<<<A line the speaker never said at all today.>>>\n<<<Too short>>>");

    expect($out['added'])->toBe(1)
        ->and($out['text'])->toContain("\n\n> We walk because it was laid for us.\n\n")
        ->and($out['text'])->not->toContain('<<<')
        ->and($out['text'])->not->toContain('never said');
});

it('marks quotable lines in a tidy only when asked, and says how many', function () {
    $sentence = 'The grace of God is the enablement of God in the life of a man.';
    $text = trim(implode(' ', array_fill(0, 6, 'Okay. '.$sentence.' It is God working in us to produce results that other people cannot produce, so take the next step today.')));
    $id = $this->postJson('/api/me/books', ['title' => 'Grace'])->assertCreated()->json('data.id');
    $this->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'T', 'body' => $text]]])->assertOk();

    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => function ($request) use ($sentence) {
        $system = $request['messages'][0]['content'];
        if (str_contains($system, 'Answer with JSON only')) {
            return Http::response(['choices' => [['message' => ['content' => '{"title":"Grace","blurb":"A talk.","chapters":[{"start":1,"title":"One"}]}']]]]);
        }
        $user = str_replace('Okay. ', '', $request['messages'][1]['content']);
        $mark = str_contains($system, '<<<') ? "\n<<<{$sentence}>>>" : '';

        return Http::response(['choices' => [['message' => ['content' => $user.$mark]]]]);
    }]);

    $this->postJson("/api/me/books/{$id}/tidy", ['strength' => 'light', 'quotes' => true])->assertStatus(202);
    $draft = $this->getJson("/api/me/books/{$id}/tidy")->assertOk()->json('data');

    expect($draft['quotes'])->toBeGreaterThan(0)
        ->and(implode("\n\n", array_column($draft['chapters'], 'body')))->toContain('> '.$sentence);
});
