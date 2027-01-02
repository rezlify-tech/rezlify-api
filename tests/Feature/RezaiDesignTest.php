<?php

use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Design;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const REZAI_DESIGN_PAGE = '<!doctype html><html><head><title>Sela</title></head><body><header><a href="index.html">Sela</a></header><main><section id="top"><h1 style="margin:0">Braids <span>that</span> last</h1><a class="btn" href="#">Book</a></section><section><h2>Prices</h2><a class="btn" href="#">Ask</a><img src="images/a.jpg" alt="Hair"></section></main></body></html>';

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-design-'.uniqid();
    config(['rezai.path' => $this->root]);
    Http::preventStrayRequests();
    Sanctum::actingAs($this->user = User::factory()->create());
    $this->project = RezaiProject::create(['user_id' => $this->user->id, 'title' => 'Sela', 'preview_token' => Str::random(40), 'version' => 1, 'status' => 'ready', 'messages' => [['from' => 'ai', 'text' => 'Ready', 'version' => 1]]]);
    File::ensureDirectoryExists($this->project->folder(1).'/images');
    File::put($this->project->folder(1).'/index.html', REZAI_DESIGN_PAGE);
});

afterEach(fn () => File::deleteDirectory($this->root));

function rezaiPage(): string
{
    $p = RezaiProject::query()->sole();

    return File::get($p->folder($p->version).'/index.html');
}

/** The first element with this tag, as the edit view names it. */
function rezaiEl(string $name, int $which = 0): array
{
    $html = rezaiPage();
    $found = array_filter(Design::elements($html), fn ($e) => $e['name'] === $name);
    $n = array_keys($found)[$which];

    return ['page' => 'index.html', 'el' => $n, 'key' => hash('crc32b', substr($html, $found[$n]['start'], $found[$n]['length']))];
}

it('styles one element or all like it, and takes changes back one at a time', function () {
    $url = "/api/me/rezai/{$this->project->id}/design";
    $this->postJson($url, [...rezaiEl('h1'), 'action' => 'style', 'set' => ['color' => '#0A7A55', 'size' => 32]])->assertOk()->assertJsonPath('data.can_step_back', true);
    expect(rezaiPage())->toContain('<h1 style="margin: 0; color: #0a7a55 !important; font-size: 32px !important; line-height: 1.2 !important" data-rz-was="margin:0">');

    $this->postJson($url, [...rezaiEl('a', 1), 'action' => 'style', 'all' => true, 'set' => ['background' => '#112233']])->assertOk();
    expect(substr_count(rezaiPage(), 'background-color: #112233'))->toBe(2);

    $this->postJson($url, ['page' => 'index.html', 'action' => 'undo'])->assertOk();
    expect(rezaiPage())->not->toContain('#112233')->toContain('#0a7a55');
    $this->postJson($url, [...rezaiEl('h1'), 'action' => 'reset'])->assertOk();
    expect(rezaiPage())->toContain('<h1 style="margin:0">');

    $this->postJson($url, [...rezaiEl('h1'), 'action' => 'style', 'set' => ['color' => 'red;x:y']])->assertStatus(422);
    $this->postJson($url, ['page' => 'index.html', 'el' => 0, 'key' => 'deadbeef', 'action' => 'hide'])->assertStatus(422);
});

it('points buttons somewhere safe', function () {
    $url = "/api/me/rezai/{$this->project->id}/design";
    $to = fn (string $kind, string $value) => $this->postJson($url, [...rezaiEl('a', 1), 'action' => 'link', 'link' => compact('kind', 'value')]);

    $to('web', 'paystack.com/pay/sela')->assertOk();
    expect(rezaiPage())->toContain('href="https://paystack.com/pay/sela" target="_blank" rel="noopener"');
    $to('whatsapp', '0800 000 0000')->assertOk();
    expect(rezaiPage())->toContain('https://wa.me/2348000000000');
    $to('section', '1')->assertOk();
    expect(rezaiPage())->toContain('href="#part-2"')->toContain('<section id="part-2">');
    $to('web', 'javascript:alert(1)')->assertStatus(422);
});

it('hides, copies and removes, and shows hidden parts while editing', function () {
    $url = "/api/me/rezai/{$this->project->id}/design";
    $this->postJson($url, [...rezaiEl('img'), 'action' => 'hide'])->assertOk();
    expect(rezaiPage())->toContain('data-rz-hidden="1"')->toContain('<style data-rz-hide>');

    $this->postJson($url, [...rezaiEl('section'), 'action' => 'duplicate'])->assertOk();
    expect(substr_count(rezaiPage(), '<h1'))->toBe(2)->and(substr_count(rezaiPage(), 'id="top"'))->toBe(1);
    $this->postJson($url, [...rezaiEl('section'), 'action' => 'remove'])->assertOk();
    expect(substr_count(rezaiPage(), '<h1'))->toBe(1);
    $this->postJson($url, [...rezaiEl('h1'), 'action' => 'remove'])->assertStatus(422);

    $shown = $this->get("/api/rezai-preview/{$this->project->preview_token}/index.html?edit=1&tool=text")->assertOk()->getContent();
    expect($shown)->toContain('data-rz-el="0:')->toContain('data-rz-sec');
});

it('finds stock pictures and puts one behind a section', function () {
    config(['pixabay.key' => 'k', 'pexels.key' => null]);
    $jpg = UploadedFile::fake()->image('a.jpg', 40, 30)->getContent();
    Http::fake([
        'pixabay.com/api/*' => Http::response(['hits' => [['id' => 7, 'webformatURL' => 'https://pixabay.com/get/s.jpg', 'largeImageURL' => 'https://pixabay.com/get/l.jpg', 'tags' => 'salon']]]),
        'pixabay.com/get/*' => Http::response($jpg),
    ]);

    $this->getJson('/api/me/rezai/photos?q=salon')->assertOk()->assertJsonPath('data.0.id', 'pb-7');
    $photo = $this->postJson('/api/me/rezai/photos', ['id' => 'pb-7'])->assertCreated()->json('data.id');

    $url = "/api/me/rezai/{$this->project->id}/design";
    $this->postJson($url, [...rezaiEl('section'), 'action' => 'style', 'set' => ['photo' => $photo]])->assertOk();
    $this->postJson($url, [...rezaiEl('section'), 'action' => 'style', 'set' => ['dark' => 65]])->assertOk();
    $name = 'images/own-'.substr($photo, -10).'.jpg';
    expect(rezaiPage())->toContain('rgba(0, 0, 0, 0.65)')->toContain($name);
    expect(is_file(RezaiProject::query()->sole()->folder(2).'/'.$name))->toBeTrue();
});
