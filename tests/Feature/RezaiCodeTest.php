<?php

use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('shows the website\'s files to its owner only', function () {
    config(['rezai.path' => $root = sys_get_temp_dir().'/rz-code-'.uniqid()]);
    Sanctum::actingAs($user = User::factory()->create());
    $project = RezaiProject::create(['user_id' => $user->id, 'title' => 'Salon', 'status' => 'ready', 'version' => 1, 'messages' => [], 'preview_token' => str_repeat('c', 40)]);
    File::ensureDirectoryExists($project->folder(1));
    File::put($project->folder(1).'/styles.css', 'body{}');
    File::put($project->folder(1).'/about.html', '<h1>About</h1>');
    File::put($project->folder(1).'/index.html', '<h1>Home</h1>');

    $this->getJson("/api/me/rezai/{$project->id}/code")->assertOk()
        ->assertJsonPath('data.0.path', 'index.html')->assertJsonPath('data.1.path', 'about.html')->assertJsonPath('data.2.text', 'body{}');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/me/rezai/{$project->id}/code")->assertNotFound();
    File::deleteDirectory($root);
});
