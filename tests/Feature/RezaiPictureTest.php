<?php

use App\Models\Setting;
use App\Jobs\BuildRezaiSite;
use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Pictures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-pic-'.uniqid();
    config(['rezai.path' => $this->root, 'rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k']]);
    Setting::set('rezai_free_daily', '5');
    Setting::set('rezai_cost_new', '1');
    Http::preventStrayRequests();
});

afterEach(fn () => File::deleteDirectory($this->root));

it('puts their photos on the website and only reads the look to copy', function () {
    Sanctum::actingAs($user = User::factory()->create());
    $photo = $this->post('/api/me/rezai/pictures', ['photo' => UploadedFile::fake()->image('shop.jpg', 3000, 2000)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $look = $this->post('/api/me/rezai/pictures', ['photo' => UploadedFile::fake()->image('look.png', 900, 700)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    expect(getimagesize(Pictures::find($user->id, $photo))[0])->toBe(1600);
    $name = Pictures::name(Pictures::find($user->id, $photo));

    Bus::fake();
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure', 'photos' => [$photo], 'look' => [$look]])
        ->assertStatus(202)->assertJsonPath('data.messages.0.text', "A website for my shop in Akure\n(Added: 1 photo and a look to copy)")->json('data.id');
    $job = null;
    Bus::assertDispatchedAfterResponse(BuildRezaiSite::class, function ($j) use (&$job) {
        $job = $j;

        return count($j->pictures) === 2;
    });

    $page = '<!doctype html><title>My Shop</title><img src="'.$name.'" alt="Our shop">';
    $answer = ['candidates' => [['content' => ['parts' => [['text' => "=== FILE: index.html ===\n{$page}\n=== END FILE ==="]]], 'finishReason' => 'STOP']]];
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('data: '.json_encode($answer)."\n\n")]);
    $job->handle();

    $project = RezaiProject::findOrFail($id);
    expect($project->status)->toBe('ready')
        ->and(is_file($project->folder(1).'/'.$name))->toBeTrue()
        ->and(glob($project->folder(1).'/images/own-*'))->toHaveCount(1);
    Http::assertSent(function ($request) {
        $parts = $request['contents'][0]['parts'];

        return count($parts) === 5 && isset($parts[2]['inlineData']) && str_contains($parts[3]['text'], 'design to follow');
    });
    $this->get(parse_url($project->present()['preview_url'], PHP_URL_PATH))->assertOk();
});

it('refuses other people\'s pictures and things that are not pictures', function () {
    Sanctum::actingAs(User::factory()->create());
    $theirs = $this->post('/api/me/rezai/pictures', ['photo' => UploadedFile::fake()->image('a.jpg', 40, 40)], ['Accept' => 'application/json'])->json('data.id');

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure', 'photos' => [$theirs]])->assertStatus(422);
    $this->post('/api/me/rezai/pictures', ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
    expect(RezaiProject::count())->toBe(0);
});

it('publishes the website with their photo in it', function () {
    Sanctum::actingAs($user = User::factory()->create(['email_verified_at' => now()]));
    $photo = $this->post('/api/me/rezai/pictures', ['photo' => UploadedFile::fake()->image('logo.png', 300, 200)], ['Accept' => 'application/json'])->json('data.id');
    Bus::fake();
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my shop in Akure', 'photos' => [$photo]])->json('data.id');
    $job = null;
    Bus::assertDispatchedAfterResponse(BuildRezaiSite::class, function ($j) use (&$job) {
        $job = $j;

        return true;
    });
    $name = Pictures::name(Pictures::find($user->id, $photo));
    $answer = ['candidates' => [['content' => ['parts' => [['text' => "=== FILE: index.html ===\n<!doctype html><title>Shop</title><img src=\"{$name}\" alt=\"logo\">\n=== END FILE ==="]]], 'finishReason' => 'STOP']]];
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('data: '.json_encode($answer)."\n\n")]);
    $job->handle();
    $this->postJson("/api/me/rezai/{$id}/publish", ['name' => 'my-shop-akure'])->assertSuccessful();
});
