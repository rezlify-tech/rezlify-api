<?php

use App\Services\Transcribe\BookWriter;
use Illuminate\Support\Facades\Http;

function cspSetup(): void
{
    config([
        'rezlify.ai.gemini_key' => null,
        'bookwriter.provider' => 'groq',
        'bookwriter.groq_request_tokens' => 7400,
        'transcribe.groq' => ['key' => 'test-key', 'base_url' => 'https://api.groq.com/openai/v1', 'model' => 'whisper-large-v3-turbo', 'chat_model' => 'openai/gpt-oss-20b'],
    ]);
    BookWriter::$sleeper = fn ($seconds) => null;
    Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => 'A written paragraph.']]]])]);
}

function cspSource(int $paragraphs): string
{
    $one = trim(str_repeat('The Lord is faithful and his mercy endures for every generation of those who trust in him. ', 10));

    return implode("\n\n", array_fill(0, $paragraphs, $one));
}

afterEach(function () {
    BookWriter::$sleeper = null;
});

it('writes a chapter built from a lot of the talk in sections that each fit the free plan', function () {
    cspSetup();

    $text = app(BookWriter::class)->chapter('Freedom', ['One point'], cspSource(60), 1200, false);

    $requests = Http::recorded();
    expect(count($requests))->toBeGreaterThan(3);
    foreach ($requests as [$request]) {
        $data = $request->data();
        $size = ceil((strlen($data['messages'][0]['content']) + strlen($data['messages'][1]['content'])) / 2.6) + $data['max_completion_tokens'];
        expect($size)->toBeLessThanOrEqual(7400);
    }
    expect($requests->first()[0]->data()['messages'][0]['content'])->toContain('first part of the chapter');
    expect($requests->last()[0]->data()['messages'][0]['content'])->toContain('last part of the chapter');
    expect($text)->toContain('A written paragraph.');
});

it('writes a short chapter in one request and tells the writer to write, not to copy speech', function () {
    cspSetup();

    app(BookWriter::class)->chapter('Short', [], cspSource(2), 300, false);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_contains($request->data()['messages'][0]['content'], 'Written, not spoken'));
});

it('keeps a chapter as it is when a second pass would be too big for one request', function () {
    cspSetup();
    $writer = app(BookWriter::class);

    expect($writer->expand('Big', str_repeat('x', 30000), str_repeat('y', 30000), 900))->toBe('');
    expect($writer->ownVoice(str_repeat('z', 20000), 1500))->toBe('');

    Http::assertNothingSent();
});
