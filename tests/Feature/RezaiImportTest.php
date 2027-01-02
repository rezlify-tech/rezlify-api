<?php

use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Documents;
use App\Services\Rezai\OldSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-import-'.uniqid();
    config(['rezai.path' => $this->root, 'rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k']]);
    Bus::fake();
    Http::preventStrayRequests();
    OldSite::$resolver = fn (string $host) => $host === 'inside.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];
    Sanctum::actingAs($this->user = User::factory()->create());
});

afterEach(function () {
    OldSite::$resolver = null;
    File::deleteDirectory($this->root);
});

it('reads a public website and sends its words to the builder', function () {
    $html = fn (string $body) => Http::response("<html><head><title>Sela Hair</title></head><body>{$body}</body></html>", 200, ['Content-Type' => 'text/html']);
    Http::fake([
        'https://selahair.com/about' => $html('<p>We have braided hair in Akure since 2019.</p>'),
        'https://selahair.com' => $html('<h1>Braids that last</h1><p>Knotless braids, washing and styling for women and children.</p><a href="/about">About</a><a href="tel:+2348000000000">Call</a><script>hidden()</script>'),
    ]);

    $made = $this->postJson('/api/me/rezai/import', ['url' => 'selahair.com'])->assertCreated()->json('data');
    expect($made['name'])->toBe('selahair.com');
    $words = File::get(Documents::find($this->user->id, $made['id']));
    expect($words)->toContain('since 2019')->toContain('tel:+2348000000000')->not->toContain('hidden()');

    $this->postJson('/api/me/rezai', ['request' => 'Make my website better', 'documents' => [$made['id']]])->assertStatus(202);
    expect(RezaiProject::query()->sole()->messages[0]['text'])->toContain('(Added: your old website)');
});

it('never contacts private or odd addresses', function (string $url) {
    Http::fake();
    $this->postJson('/api/me/rezai/import', ['url' => $url])->assertStatus(422);
    Http::assertNothingSent();
})->with(['inside.example.com', 'http://127.0.0.1', 'localhost', 'file:///etc/passwd', 'https://user:pass@selahair.com', 'https://selahair.com:8080', '169.254.169.254', '2130706433']);

it('checks every place a website sends it to', function () {
    Http::fake(['https://selahair.com' => Http::response('', 302, ['Location' => 'http://inside.example.com/'])]);
    $this->postJson('/api/me/rezai/import', ['url' => 'https://selahair.com'])->assertStatus(422);
    Http::assertSentCount(1);
});
