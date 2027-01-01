<?php

use App\Models\Setting;
use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-aip-'.uniqid();
    config(['hosting.path' => $this->root.'/live', 'hosting.min_free_bytes' => 0, 'rezai.path' => $this->root.'/drafts',
        'rezai.model' => 'gemini:test-model',
        'rezai.keys' => ['gemini' => 'k', 'claude' => null, 'openai' => null, 'mistral' => null, 'groq' => null]]);
    Setting::set('rezai_free_daily', '3');
    Setting::set('rezai_cost_new', '1');
    Http::preventStrayRequests();
});

afterEach(fn () => File::deleteDirectory($this->root));

/** Gemini's streamed answer: the text arrives in two parts. */
function rezaiStream(array $files, string $finish = 'STOP'): string
{
    $text = collect($files)->map(fn ($body, $path) => "=== FILE: {$path} ===\n{$body}\n=== END FILE ===")->implode("\n\n");
    $half = intdiv(strlen($text), 2);
    $part = fn (string $t, ?string $f) => 'data: '.json_encode(['candidates' => [array_filter(['content' => ['parts' => [['text' => $t]]], 'finishReason' => $f])],
        'usageMetadata' => ['promptTokenCount' => 900, 'candidatesTokenCount' => 100]])."\r\n\r\n";

    return $part(substr($text, 0, $half), null).$part(substr($text, $half), $finish);
}

it('builds, previews, changes, undoes and publishes', function () {
    $me = User::factory()->create(['email_verified_at' => now()]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
        ->push(rezaiStream(['index.html' => '<title>Sela Studio | Akure</title><link rel="stylesheet" href="styles.css"><h1>Hello</h1>', 'about.html' => '<h1>About</h1>', 'styles.css' => 'body{}']))
        ->push(rezaiStream(['about.html' => '<h1>Our story</h1>']))]);

    $id = $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->assertStatus(202)->json('data.id');

    $made = $this->getJson("/api/me/rezai/{$id}")->assertOk()->json('data');
    expect($made['status'])->toBe('ready')->and($made['title'])->toBe('Sela Studio')->and($made['version'])->toBe(1)
        ->and($made['left_today'])->toBe(2)
        ->and(collect($made['pages'])->pluck('done', 'file')->all())->toBe(['index.html' => true, 'about.html' => true, 'styles.css' => true]);

    $preview = parse_url($made['preview_url'], PHP_URL_PATH);
    $page = $this->get($preview)->assertOk();
    expect($page->headers->get('Content-Security-Policy'))->toStartWith('sandbox')->not->toContain('allow-same-origin')
        ->and($page->headers->get('Cache-Control'))->toContain('no-store');
    $this->get(str_replace('index.html', 'styles.css', $preview))->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8');
    $this->get(str_replace('index.html', 'missing.html', $preview))->assertNotFound();

    $this->postJson("/api/me/rezai/{$id}/changes", ['request' => 'Rewrite the about page'])->assertStatus(202);
    $project = RezaiProject::findOrFail($id);
    expect($project->version)->toBe(2)->and(File::get($project->folder(2).'/about.html'))->toContain('Our story')
        ->and(File::get($project->folder(2).'/index.html'))->toContain('Hello');

    $this->postJson("/api/me/rezai/{$id}/undo")->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.can_undo', false);

    $this->postJson("/api/me/rezai/{$id}/publish", ['name' => 'sela-studio'])->assertOk()
        ->assertJsonPath('data.site.name', 'sela-studio')->assertJsonPath('data.unpublished_changes', false);
    expect(File::get($this->root.'/live/sela-studio/live/about.html'))->toContain('About');
    // Publishing again updates the same address.
    $this->postJson("/api/me/rezai/{$id}/publish")->assertOk()->assertJsonPath('data.site.name', 'sela-studio');

    $this->deleteJson("/api/me/rezai/{$id}")->assertOk();
    expect(is_dir($project->folder()))->toBeFalse()->and(is_file($this->root.'/live/sela-studio/live/index.html'))->toBeTrue();
});

it('keeps projects private and needs a confirmed email', function () {
    $me = User::factory()->create(['email_verified_at' => null]);
    $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->assertForbidden();

    $project = RezaiProject::create(['user_id' => User::factory()->create()->id, 'title' => 'Theirs', 'status' => 'ready', 'messages' => [], 'version' => 1, 'preview_token' => str_repeat('a', 40)]);
    $this->getJson("/api/me/rezai/{$project->id}")->assertNotFound();
    $this->deleteJson("/api/me/rezai/{$project->id}")->assertNotFound();
});

it('does not count a build that failed, and hides the provider\'s words', function () {
    $me = User::factory()->create(['email_verified_at' => now()]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('{"error":"quota secret-detail"}', 429)]);

    $id = $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->assertStatus(202)->json('data.id');
    $made = $this->getJson("/api/me/rezai/{$id}")->json('data');

    expect($made['status'])->toBe('failed')->and($made['error'])->toContain('busy')->and(json_encode($made))->not->toContain('secret-detail')
        ->and($made['left_today'])->toBe(3)->and($made['preview_url'])->toBeNull();
});

it('refuses what the model refuses, stops at the daily limit, and says when it is off', function () {
    $me = User::factory()->create(['email_verified_at' => now()]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
        ->push('data: '.json_encode(['candidates' => [['content' => ['parts' => [['text' => '=== REFUSE: We cannot copy a bank. ===']]], 'finishReason' => 'STOP']]])."\n\n")]);

    $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'Copy my bank login page'])->assertStatus(202);
    expect(RezaiProject::first()->error)->toBe('We cannot copy a bank.');

    Setting::set('rezai_free_daily', '0');
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->assertStatus(422);

    Setting::set('rezai_free_daily', '3');
    config(['rezai.model' => null]);
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->assertStatus(503);
    expect(RezaiProject::count())->toBe(1);
});

it('builds a draft from the command line', function () {
    User::factory()->create(['email' => 'cli@example.com']);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(rezaiStream(['index.html' => '<h1>Hi</h1>']))]);

    $this->artisan('rezai:draft', ['request' => 'A website for my salon', '--email' => 'cli@example.com'])
        ->expectsOutputToContain('/api/rezai-preview/')->assertSuccessful();
});

/** One streamed answer holding exactly this text. */
function rezaiSays(string $text): string
{
    return 'data: '.json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 5, 'candidatesTokenCount' => 5]])."\r\n\r\n";
}

it('applies small edits for a change, thinking less', function () {
    config(['rezai.model' => 'gemini:gemini-4-test']);
    $me = User::factory()->create(['email_verified_at' => now()]);
    $edit = "=== EDIT: styles.css ===\n<<<<<<< FIND\n  --brand: green;\n=======\n  --brand: navy;\n>>>>>>> END\n<<<<<<< FIND\n.gone { display: none }\n=======\n>>>>>>> END\n=== END EDIT ===";
    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
        ->push(rezaiStream(['index.html' => '<h1>Hi</h1>', 'styles.css' => ":root {\n  --brand: green;\n}\n.gone { display: none }"]))
        ->push(rezaiSays($edit))]);

    $id = $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->json('data.id');
    $this->postJson("/api/me/rezai/{$id}/changes", ['request' => 'Make it navy'])->assertStatus(202);

    $project = RezaiProject::findOrFail($id);
    expect($project->version)->toBe(2)
        ->and(File::get($project->folder(2).'/styles.css'))->toContain('--brand: navy;')->not->toContain('green')->not->toContain('.gone')
        ->and(collect($project->pages)->pluck('done', 'file')->all())->toBe(['styles.css' => true]);
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data()['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null);
    expect($sent->values()->all())->toBe([null, 'low']);
});

it('asks for the whole file when a small edit does not fit', function () {
    $me = User::factory()->create(['email_verified_at' => now()]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
        ->push(rezaiStream(['index.html' => '<h1>Hi</h1>']))
        ->push(rezaiSays("=== EDIT: index.html ===\n<<<<<<< FIND\nnot in the file\n=======\nx\n>>>>>>> END\n=== END EDIT ==="))
        ->push(rezaiStream(['index.html' => '<h1>Welcome</h1>']))]);

    $id = $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->json('data.id');
    $this->postJson("/api/me/rezai/{$id}/changes", ['request' => 'Greet people'])->assertStatus(202);

    $project = RezaiProject::findOrFail($id);
    expect($project->version)->toBe(2)->and(File::get($project->folder(2).'/index.html'))->toContain('Welcome');
    Http::assertSentCount(3);
});

it('hands the build to the worker, which finishes it', function () {
    config(['rezai.queue' => true]);
    $me = User::factory()->create(['email_verified_at' => now()]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(rezaiStream(['index.html' => '<title>Sela Studio</title><h1>Hello</h1>']))]);

    $id = $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])
        ->assertStatus(202)->assertJsonPath('data.status', 'working')->assertJsonPath('data.step', 'design')->json('data.id');
    expect(DB::table('jobs')->where('queue', 'rezai')->count())->toBe(1);
    Http::assertNothingSent();

    // Waiting in line for a long while is not the same as a build that died, and still blocks a second one.
    $this->travel(30)->minutes();
    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.status', 'working');
    $this->postJson('/api/me/rezai', ['request' => 'Another website please'])->assertStatus(422);

    $this->artisan('queue:work', ['connection' => 'rezai', '--queue' => 'rezai', '--once' => true]);
    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.status', 'ready')->assertJsonPath('data.version', 1);
    expect(DB::table('jobs')->count())->toBe(0);
});

it('tells the person and gives the build back when the worker stops it', function () {
    config(['rezai.queue' => true]);
    $me = User::factory()->create(['email_verified_at' => now()]);
    $id = $this->actingAs($me)->postJson('/api/me/rezai', ['request' => 'A website for my salon'])->assertStatus(202)->json('data.id');

    (new App\Jobs\BuildRezaiSite($id, 'A website for my salon'))->failed(new RuntimeException('timed out'));

    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.left_today', 3)
        ->assertJsonPath('data.error', 'The build stopped before it finished. Please try again.');
});
