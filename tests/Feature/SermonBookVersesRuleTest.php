<?php

use App\Services\Transcribe\BookWriter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

it('lets the writer add verses only without building new teaching on them', function () {
    config(['bookwriter.provider' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1']);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => 'Text.']]]])]);

    $w = new BookWriter();
    $w->chapter('Title', ['a point'], 'Some source text.', 300, true);
    $w->chapter('Title', ['a point'], 'Some source text.', 300, false);

    $prompts = collect(Http::recorded())->map(fn ($p) => $p[0]['messages'][0]['content']);
    expect($prompts[0])->toContain('Do not build any teaching, claim or explanation on an added passage')
        ->and($prompts[1])->not->toContain('Do not build any teaching');
});
