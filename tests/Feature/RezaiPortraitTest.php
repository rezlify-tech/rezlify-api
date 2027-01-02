<?php

use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

function portraitSite(User $user, string $src): RezaiProject
{
    config(['rezai.path' => storage_path('framework/testing/rezai-portrait')]);
    $project = RezaiProject::create(['user_id' => $user->id, 'title' => 'Portfolio', 'status' => 'ready', 'version' => 1, 'messages' => [], 'preview_token' => str_repeat('p', 40)]);
    File::ensureDirectoryExists($project->folder(1).'/images');
    File::put($project->folder(1).'/images/photo-1.jpg', 'picture-bytes');
    File::put($project->folder(1).'/index.html', '<!doctype html><html><head></head><body><header><img src="images/photo-1.jpg" alt="Logo"></header><section><h1>Hello</h1><img data-rz-you src="'.$src.'" alt="Me"></section></body></html>');

    return $project;
}

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/rezai-portrait')));

it('asks for their own photo where the builder marked one, until a cut-out is there', function () {
    $user = User::factory()->create();
    $project = portraitSite($user, 'images/photo-1.jpg');

    expect($project->present()['wants_photo'])->toBe(['page' => 'index.html', 'index' => 1, 'src' => 'images/photo-1.jpg']);

    File::put($project->folder(1).'/index.html', '<html><body><img data-rz-you src="images/own-abc123.png" alt="Me"></body></html>');
    expect($project->present()['wants_photo'])->toBeNull();
});

it('gives a picture of the website to its owner only', function () {
    $user = User::factory()->create();
    $project = portraitSite($user, 'images/photo-1.jpg');

    $this->actingAs($user)->getJson("/api/me/rezai/{$project->id}/picture?name=images/photo-1.jpg")
        ->assertOk()->assertJsonPath('data.data', 'data:image/jpeg;base64,'.base64_encode('picture-bytes'));
    $this->actingAs($user)->getJson("/api/me/rezai/{$project->id}/picture?name=../index.html")->assertNotFound();
    $this->actingAs(User::factory()->create())->getJson("/api/me/rezai/{$project->id}/picture?name=images/photo-1.jpg")->assertNotFound();
});
