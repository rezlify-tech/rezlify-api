<?php

use App\Models\Setting;
use App\Jobs\BuildRezaiSite;
use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\SiteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-reply-'.uniqid();
    config(['rezai.path' => $this->root, 'rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k']]);
    Setting::set('rezai_free_daily', '5');
    Setting::set('rezai_cost_new', '1');
    Http::preventStrayRequests();
});

afterEach(fn () => File::deleteDirectory($this->root));

it('keeps what the builder says about its work and lists every page', function () {
    Sanctum::actingAs(User::factory()->create());
    Bus::fake();
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure'])->json('data.id');
    $job = null;
    Bus::assertDispatchedAfterResponse(BuildRezaiSite::class, function ($j) use (&$job) {
        $job = $j;

        return true;
    });
    $text = "=== FILE: index.html ===\n<!doctype html><title>Shop</title>\n=== END FILE ===\n\n=== FILE: about.html ===\n<!doctype html><title>About</title>\n=== END FILE ===\n\n"
        ."=== NOTE ===\nTITLE: Built your shop website\nI made a **home** page and an about page.\nAdd your phone number.\n=== END NOTE ===";
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('data: '.json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]])."\n\n")]);
    $job->handle();

    $shown = RezaiProject::findOrFail($id)->present();
    expect($shown['site_pages'])->toBe(['index.html', 'about.html'])
        ->and($shown['messages'][1]['text'])->toBe("I made a home page and an about page.\nAdd your phone number.")
        ->and($shown['messages'][1]['label'])->toBe('Built your shop website')
        ->and($shown['messages'][1]['version'])->toBe(1)
        ->and($shown['messages'][1]['at'])->not->toBeEmpty();
});

it('manages without a note', function () {
    expect(SiteBuilder::note("=== FILE: index.html ===\n<p></p>\n=== END FILE ==="))->toBe(['title' => '', 'note' => '']);
});
