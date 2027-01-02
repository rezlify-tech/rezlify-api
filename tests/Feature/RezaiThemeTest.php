<?php

use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

const THEMED_CSS = <<<'CSS'
:root { --brand: #7c3aed; --on: #fff; }
body { background: #ffffff; color: #111111; font-family: Arial, "Arial Black", sans-serif; }
#add:hover { color: var(--brand); }
.btn { background: var(--brand); color: var(--on); border-radius: 12px; box-shadow: 0 2px 8px rgba(0, 0, 0, .2); }
.dot { border-radius: 50%; background: rgba(124, 58, 237, .15); }
.hero { background: linear-gradient(rgba(0,0,0,.5), rgba(0,0,0,.5)), url("a#abc.jpg"); }
.foot { background: #111111; color: #ffffff; }
CSS;

function themed(User $user): RezaiProject
{
    config(['rezai.path' => storage_path('framework/testing/rezai-theme')]);
    $project = RezaiProject::create(['user_id' => $user->id, 'title' => 'Shop', 'status' => 'ready', 'version' => 1, 'messages' => [], 'preview_token' => str_repeat('t', 40)]);
    File::ensureDirectoryExists($project->folder(1));
    File::put($project->folder(1).'/index.html', '<html><head><link rel="stylesheet" href="styles.css"></head><body><h1>Shop</h1></body></html>');
    File::put($project->folder(1).'/styles.css', THEMED_CSS);

    return $project;
}

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/rezai-theme')));

it('lists the colours, applies a theme and steps back', function () {
    $user = User::factory()->create();
    $project = themed($user);
    $url = "/api/me/rezai/{$project->id}/theme";

    $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('data.colours.0.hex', '#ffffff')->assertJsonCount(7, 'data.themes')->assertJsonCount(6, 'data.fonts');

    $this->actingAs($user)->postJson($url, ['action' => 'theme', 'value' => 'forest'])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.can_step_back', true);
    $css = File::get($project->fresh()->folder(2).'/styles.css');
    expect($css)->toContain('--brand: #0a7a55')->toContain('color: #17231d')->toContain('color: #ffffff; border-radius')->toContain('rgba(10, 122, 85, 0.15)')
        ->toContain('rgba(0, 0, 0, .2)')->toContain('"Arial Black"')->toContain('url("a#abc.jpg")')->toContain('#add:hover')->toContain('.foot { background: #17231d; color: #f6f7f4; }');

    $this->actingAs($user)->postJson("/api/me/rezai/{$project->id}/design", ['page' => 'index.html', 'action' => 'undo'])->assertOk();
    expect(File::get($project->fresh()->folder(2).'/styles.css'))->toBe(THEMED_CSS);
});

it('changes one colour, the lettering, corners and spacing without piling up', function () {
    $user = User::factory()->create();
    $project = themed($user);
    $url = "/api/me/rezai/{$project->id}/theme";
    $do = fn (array $body) => $this->actingAs($user)->postJson($url, $body)->assertOk();

    $do(['action' => 'colour', 'from' => '#7c3aed', 'to' => '#c0392b']);
    $do(['action' => 'font', 'value' => 'classic']);
    $do(['action' => 'font', 'value' => 'tech']);
    $do(['action' => 'corners', 'value' => 'sharp']);
    $do(['action' => 'spacing', 'value' => 'roomy']);
    $do(['action' => 'spacing', 'value' => 'normal']);
    $css = File::get($project->fresh()->folder($project->fresh()->version).'/styles.css');

    expect($css)->toContain('--brand: #c0392b')->toContain('rgba(192, 57, 43, 0.15)')->toContain('Space+Grotesk')->not->toContain('Playfair')
        ->toContain('border-radius: 0px; box-shadow')->toContain('border-radius: 50%')->not->toContain('rz-spacing');
    expect(substr_count($css, '@import'))->toBe(1)->and(str_starts_with($css, '/* rz-fonts */'))->toBeTrue();

    $this->actingAs($user)->postJson($url, ['action' => 'theme', 'value' => 'nope'])->assertStatus(422);
    $this->actingAs($user)->postJson($url, ['action' => 'colour', 'from' => '#123123', 'to' => '#000000'])->assertStatus(422);
    $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
});

it('turns a light website into the night theme with readable buttons', function () {
    $project = themed(User::factory()->create());
    Theme::theme($project->folder(1), 'night');
    $css = File::get($project->folder(1).'/styles.css');

    expect($css)->toContain('body { background: #101214; color: #f2f3f4;')->toContain('color: #06231e; border-radius');
});
