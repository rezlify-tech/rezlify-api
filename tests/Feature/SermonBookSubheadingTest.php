<?php

use App\Services\Transcribe\BookWriter;
use App\Support\BookTypst;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

it('draws subheadings in the PDF as headings, never with the ### marks', function () {
    $body = "Opening words of the chapter.\n\n### The Pattern of Abundance\n\nThe first paragraph under it.\n\n### Straight After\nText on the very next line.\n\nClosing words.";

    foreach (['classic', 'modern', 'devotional'] as $design) {
        $src = BookTypst::source([
            'title' => 'T', 'subtitle' => '', 'author' => 'A', 'design' => $design,
            'settings' => ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => [['id' => 'a', 'title' => 'One', 'body' => $body]],
        ], null, null);

        expect($src)->not->toContain('"### ')->not->toContain('###')
            ->and($src)->toContain('"The Pattern of Abundance"')
            ->and($src)->toContain('"Straight After"')
            ->and($src)->toContain('"Text on the very next line."');
    }

});

it('tells the writer not to give reasons the preacher did not give', function () {
    config(['bookwriter.provider' => 'groq', 'transcribe.groq.key' => 'gsk_test', 'transcribe.groq.base_url' => 'https://api.groq.com/openai/v1']);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => 'Text.']]]])]);

    $w = new BookWriter();
    $w->chapter('Title', ['a point'], 'Some source text.', 300, false);
    $w->expand('Title', 'Short draft.', 'Some source text.', 300);

    $sent = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]['messages'][0]['content'], 'Never give reasons, motives, conflicts or causes'));
    expect($sent)->toHaveCount(2);
});
