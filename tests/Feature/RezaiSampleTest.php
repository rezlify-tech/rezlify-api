<?php

use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

it('lists the sample names still on the pages', function () {
    config(['rezai.path' => storage_path('framework/testing/rezai-sample')]);
    $user = User::factory()->create();
    $project = RezaiProject::create(['user_id' => $user->id, 'title' => 'Portfolio', 'status' => 'ready', 'version' => 1, 'messages' => [], 'preview_token' => str_repeat('s', 40)]);
    File::ensureDirectoryExists($project->folder(1));
    File::put($project->folder(1).'/index.html', '<html><head><meta name="rz-sample" content="Ada Okafor | Kiln &amp; Clay | Gone Studio"></head><body><h1>Ada Okafor</h1></body></html>');
    File::put($project->folder(1).'/works.html', '<html><body><h2>Kiln &amp; Clay</h2></body></html>');

    expect($project->present()['samples'])->toBe(['Ada Okafor', 'Kiln & Clay']);

    File::deleteDirectory(config('rezai.path'));
});
