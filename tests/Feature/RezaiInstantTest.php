<?php

use App\Services\Rezai\Design;
use App\Services\Rezai\Theme;
use Illuminate\Support\Facades\File;

it('says how each element is known, and the answer follows a change of its tag', function () {
    $html = '<html><body><h1 class="a">Hi</h1><p>There</p></body></html>';
    $keys = Design::keys($html);
    expect($keys)->toHaveCount(2)->and($keys[0])->toBe(hash('crc32b', '<h1 class="a">'));

    $after = Design::keys(Design::apply($html, 0, ['css' => ['color' => '#000000']]));
    expect($after[0])->not->toBe($keys[0])->and($after[1])->toBe($keys[1]);
});

it('works out every ready-made look without touching the website', function () {
    $folder = sys_get_temp_dir().'/rz-looks-'.uniqid();
    File::ensureDirectoryExists($folder);
    File::put($folder.'/styles.css', 'body{background:#ffffff;color:#111111}a{background:#7c3aed;color:#fff;border-radius:4px}');
    File::put($folder.'/index.html', '<html><head><link rel="stylesheet" href="styles.css"><style>h1{color:#7c3aed}</style></head><body><h1>Hi</h1></body></html>');
    $before = File::get($folder.'/styles.css');

    $looks = Theme::looks($folder, 'index.html');

    expect($looks)->toHaveCount(count(Theme::THEMES) + count(Theme::FONTS) + count(Theme::CORNERS) + count(Theme::SPACING))
        ->and($looks['theme:forest']['files']['styles.css'])->toContain('#0a7a55')
        ->and($looks['theme:forest']['blocks'][0])->toContain('#0a7a55')
        ->and($looks['corners:round']['files']['styles.css'])->toContain('999px')
        ->and(File::get($folder.'/styles.css'))->toBe($before);
    File::deleteDirectory($folder);
});

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

it('serves the looks, and sends the new keys back with a design change', function () {
    config(['rezai.path' => storage_path('framework/testing/rezai-instant')]);
    $user = App\Models\User::factory()->create(['email_verified_at' => now()]);
    $project = App\Models\RezaiProject::create(['user_id' => $user->id, 'title' => 'Shop', 'status' => 'ready', 'version' => 1, 'messages' => [], 'preview_token' => str_repeat('k', 40)]);
    File::ensureDirectoryExists($project->folder(1));
    File::put($project->folder(1).'/index.html', '<html><head><link rel="stylesheet" href="styles.css"></head><body><h1>Shop</h1></body></html>');
    File::put($project->folder(1).'/styles.css', 'body{background:#ffffff;color:#111111}');

    $this->actingAs($user)->getJson("/api/me/rezai/{$project->id}/theme/looks?page=index.html")->assertOk()->assertJsonStructure(['data' => ['theme:night' => ['files', 'blocks']]]);

    $was = Design::keys(File::get($project->folder(1).'/index.html'))[0];
    $keys = $this->postJson("/api/me/rezai/{$project->id}/design", ['page' => 'index.html', 'action' => 'style', 'el' => 0, 'key' => $was, 'set' => ['color' => '#0a7a55']])
        ->assertOk()->json('data.keys');
    expect($keys[0])->not->toBe($was);
    $this->postJson("/api/me/rezai/{$project->id}/design", ['page' => 'index.html', 'action' => 'style', 'el' => 0, 'key' => $keys[0], 'set' => ['size' => 40]])->assertOk();
    File::deleteDirectory(storage_path('framework/testing/rezai-instant'));
});
