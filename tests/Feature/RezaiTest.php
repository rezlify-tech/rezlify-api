<?php

use App\Models\HostedSite;
use App\Models\User;
use App\Services\Rezai\Llm;
use App\Services\Rezai\RezaiProblem;
use App\Services\Rezai\SiteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->rezaiFolder = sys_get_temp_dir().'/rz-ai-'.uniqid();
    config(['hosting.path' => $this->rezaiFolder, 'hosting.min_free_bytes' => 0, 'pexels.key' => 'px',
        'rezai.keys' => ['gemini' => 'k', 'claude' => null, 'openai' => null, 'mistral' => null, 'groq' => null]]);
    Http::preventStrayRequests();
});

afterEach(fn () => File::deleteDirectory($this->rezaiFolder));

function rezaiFiles(array $files): string
{
    return collect($files)->map(fn ($body, $path) => "=== FILE: {$path} ===\n{$body}\n=== END FILE ===")->implode("\n\n");
}

function rezaiAnswer(string $text, string $finish = 'STOP'): array
{
    return ['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => $finish]], 'usageMetadata' => ['promptTokenCount' => 900, 'candidatesTokenCount' => 4000]];
}

it('builds several pages, fetches the photo, publishes, then changes one page', function () {
    $owner = User::factory()->create(['email' => 'o@example.com']);
    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(rezaiAnswer(rezaiFiles(['index.html' => '<img src="stock:salon chair" alt="Chair"><a href="about.html">About</a>', 'about.html' => '<h1>About</h1>', 'styles.css' => 'body{}'])))
            ->push(rezaiAnswer(rezaiFiles(['about.html' => '<h1>Our story</h1>']))),
        'api.pexels.com/v1/search*' => Http::response(['photos' => [['id' => 7, 'src' => ['medium' => 'https://images.pexels.com/7.jpg']]]]),
        'api.pexels.com/v1/photos/7' => Http::response(['id' => 7, 'src' => ['large2x' => 'https://images.pexels.com/7-big.jpg']]),
        'images.pexels.com/*' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')),
    ]);

    $this->artisan('rezai:try', ['request' => 'A salon website', '--model' => 'gemini:test-model', '--email' => 'o@example.com', '--name' => 'ai-salon'])->assertSuccessful();
    $live = $this->rezaiFolder.'/ai-salon/live';
    expect(File::get($live.'/index.html'))->toContain('src="images/')->not->toContain('stock:')
        ->and(File::allFiles($live.'/images'))->toHaveCount(1);

    $this->artisan('rezai:try', ['request' => 'Rewrite the about page', '--model' => 'gemini:test-model', '--email' => 'o@example.com', '--name' => 'ai-salon'])->assertSuccessful();
    expect(File::get($live.'/about.html'))->toContain('Our story')
        ->and(File::get($live.'/index.html'))->toContain('src="images/')
        ->and(File::allFiles($live.'/images'))->toHaveCount(1)
        ->and(HostedSite::where('user_id', $owner->id)->first()->live_version)->toBe(2);
});

it('will not save a refused, unsafe or unfinished answer', function (string $text, string $finish, string $words) {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(rezaiAnswer($text, $finish))]);
    expect(fn () => SiteBuilder::build('x', 'gemini:test-model'))->toThrow(RezaiProblem::class, $words);
})->with([
    'refused' => ['=== REFUSE: I cannot copy a bank. ===', 'STOP', 'I cannot copy a bank.'],
    'password' => ["=== FILE: index.html ===\n<input type=\"password\">\n=== END FILE ===", 'STOP', 'passwords'],
    'form elsewhere' => ["=== FILE: index.html ===\n<form action=\"https://evil.example/x\"></form>\n=== END FILE ===", 'STOP', 'elsewhere'],
    'bad path' => ["=== FILE: ../x.html ===\nx\n=== END FILE ===", 'STOP', 'name we cannot use'],
    'no files' => ['Here is your site!', 'STOP', 'did not answer'],
    'cut off' => ['=== FILE: index.html ===', 'MAX_TOKENS', 'cut off'],
]);

it('lists the models a key can use', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
        ['name' => 'models/writer', 'supportedGenerationMethods' => ['generateContent']],
        ['name' => 'models/embedder', 'supportedGenerationMethods' => ['embedContent']],
    ]])]);
    expect(Llm::models('gemini'))->toBe(['writer']);
});

it('uses Pixabay when Pexels has no key, and says why when neither works', function () {
    config(['pexels.key' => null, 'pixabay.key' => 'pb', 'pixabay.base_url' => 'https://pixabay.com/api/']);
    Http::fake([
        'pixabay.com/api/*' => Http::sequence()->push(['hits' => [['largeImageURL' => 'https://pixabay.com/get/a.png']]])->push('', 400),
        'pixabay.com/get/*' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')),
    ]);
    $this->artisan('rezai:photos')->expectsOutputToContain('Photos work, from Pixabay.')->assertSuccessful();
    $this->artisan('rezai:photos')->expectsOutputToContain('Pixabay: the search was refused (400)')->assertFailed();
});

it('never puts the same photo on a website twice', function () {
    config(['pexels.key' => null, 'pixabay.key' => 'pb', 'pixabay.base_url' => 'https://pixabay.com/api/']);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    Http::fake([
        'pixabay.com/api/*' => Http::response(['hits' => [['id' => 1, 'largeImageURL' => 'https://pixabay.com/get/one.jpg'], ['id' => 2, 'largeImageURL' => 'https://pixabay.com/get/two.jpg']]]),
        'pixabay.com/get/*' => Http::response($png),
    ]);

    SiteBuilder::save(['index.html' => '<img src="stock:african hair"><img src="stock:african salon">'], $this->rezaiFolder.'/two');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/get/one.jpg'));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/get/two.jpg'));
});
