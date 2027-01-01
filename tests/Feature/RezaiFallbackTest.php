<?php

use App\Services\Rezai\Llm;
use App\Services\Rezai\RezaiProviderProblem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['rezai.model' => 'gemini:gemini-helium', 'rezai.fallback' => 'gemini:gemini-4-hydrogen', 'rezai.keys' => ['gemini' => 'k']]);
    Http::preventStrayRequests();
});

function rezaiGood(): array
{
    return ['candidates' => [['content' => ['parts' => [['text' => 'Hello']]], 'finishReason' => 'STOP']]];
}

it('asks the second model when the first is busy', function () {
    Http::fake(['*gemini-helium*' => Http::response(['error' => 'high demand'], 503), '*gemini-4-hydrogen*' => Http::response(rezaiGood())]);
    expect(Llm::write('gemini:gemini-helium', 's', 'p', null, 'low')['text'])->toBe('Hello');
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'helium') && data_get($r->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'low');
});

it('asks the second model when the first never answers', function () {
    Http::fake(['*gemini-helium*' => fn () => throw new ConnectionException('cURL error 28'), '*gemini-4-hydrogen*' => Http::response(rezaiGood())]);
    expect(Llm::write('gemini:gemini-helium', 's', 'p')['text'])->toBe('Hello');
});

it('says so when both fail, and leaves a model named by hand alone', function () {
    Http::fake(['*' => Http::response(['error' => 'high demand'], 503)]);
    expect(fn () => Llm::write('gemini:gemini-helium', 's', 'p'))->toThrow(RezaiProviderProblem::class);
    Http::assertSentCount(2);
    expect(fn () => Llm::write('gemini:gemini-3.8-flash', 's', 'p'))->toThrow(RezaiProviderProblem::class);
    Http::assertSentCount(3);
});
