<?php

use App\Models\Setting;
use App\Jobs\BuildRezaiSite;
use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Projects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-build-'.uniqid();
    config(['rezai.path' => $this->root, 'rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k'], 'rezai.queue' => false]);
    Setting::set('rezai_free_daily', '5');
    Setting::set('rezai_cost_new', '1');
    Http::preventStrayRequests();
    Sanctum::actingAs($this->user = User::factory()->create());
    Bus::fake();
});

afterEach(fn () => File::deleteDirectory($this->root));

function rezaiStartedJob(): BuildRezaiSite
{
    $jobs = Bus::dispatchedAfterResponse(BuildRezaiSite::class);

    return $jobs->last();
}

function rezaiFakeAnswer(string $text): void
{
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('data: '.json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]])."\n\n")]);
}

it('shows the opening line and keeps it under the request', function () {
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure'])->json('data.id');
    rezaiFakeAnswer("=== PLAN ===\nI'm building a site for your shop.\n=== END PLAN ===\n=== FILE: index.html ===\n<!doctype html><title>Shop</title>\n=== END FILE ===\n=== NOTE ===\nTITLE: Built your shop website\nDone.\n=== END NOTE ===");
    rezaiStartedJob()->handle();

    $messages = RezaiProject::findOrFail($id)->messages;
    expect(array_column($messages, 'text'))->toBe(['A website for my shop in Akure', "I'm building a site for your shop.", 'Done.'])
        ->and($messages[1]['kind'])->toBe('plan');
});

it('throws away a build that was stopped', function () {
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure'])->json('data.id');
    $job = rezaiStartedJob();
    $left = Projects::left($this->user->id);
    $this->postJson("/api/me/rezai/{$id}/stop")->assertOk()->assertJsonPath('data.status', 'failed');
    expect(Projects::left($this->user->id))->toBe($left);

    $job->handle();
    Http::assertNothingSent();
    expect(RezaiProject::findOrFail($id)->version)->toBe(0);
});

it('drops the work of a build stopped while it was writing', function () {
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure'])->json('data.id');
    $job = rezaiStartedJob();
    Http::fake(['generativelanguage.googleapis.com/*' => function () use ($id) {
        $this->postJson("/api/me/rezai/{$id}/stop")->assertOk();

        return Http::response('data: '.json_encode(['candidates' => [['content' => ['parts' => [['text' => "=== FILE: index.html ===\n<p></p>\n=== END FILE ==="]]], 'finishReason' => 'STOP']]])."\n\n");
    }]);
    $job->handle();

    $project = RezaiProject::findOrFail($id);
    expect($project->version)->toBe(0)->and($project->status)->toBe('failed')
        ->and(collect($project->messages)->last()['text'])->toStartWith('You stopped this build');
});

it('serves pictures of the website still being built', function () {
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure'])->json('data.id');
    $project = RezaiProject::findOrFail($id);
    $project->forceFill(['step' => 'photos'])->save();
    File::ensureDirectoryExists($project->folder(1).'/images');
    File::put($project->folder(1).'/images/a.jpg', 'x');

    $photos = $project->fresh()->present()['photos'];
    expect($photos)->toHaveCount(1)->and($photos[0])->toContain('/building/images/a.jpg');
    $this->get(parse_url($photos[0], PHP_URL_PATH))->assertOk();
});
