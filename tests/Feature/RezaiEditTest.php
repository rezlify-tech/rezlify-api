<?php

use App\Models\Setting;
use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Pictures;
use App\Services\Rezai\VisualEdit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-edit-'.uniqid();
    config(['rezai.path' => $this->root]);
    Setting::set('rezai_free_daily', '5');
    Setting::set('rezai_cost_new', '1');
    Sanctum::actingAs($this->user = User::factory()->create());
    $this->project = RezaiProject::create(['user_id' => $this->user->id, 'title' => 'Salon', 'preview_token' => str_repeat('a', 40), 'status' => 'ready', 'version' => 1, 'messages' => []]);
    File::ensureDirectoryExists($this->project->folder(1).'/images');
    File::put($this->project->folder(1).'/index.html', rezaiEditPage());
    File::put($this->project->folder(1).'/about.html', '<html><body><footer>Call 0800 000 0000</footer></body></html>');
    File::put($this->project->folder(1).'/images/a.jpg', 'x');
});

afterEach(fn () => File::deleteDirectory($this->root));

function rezaiEditPage(): string
{
    return "<!doctype html>\n<html><head><title>Salon</title><style>p{color:red}</style></head>\n<body>\n<h1>Braids &amp; beauty</h1>\n<p data-x=\"a>b\">We are <b>open</b> daily.</p>\n<picture><source srcset=\"images/b.jpg\"><img class=\"hero\" src=\"images/a.jpg\" srcset=\"images/a.jpg 2x\" alt=\"Hair\"></picture>\n<svg><text>icon</text></svg>\n<footer>Call 0800 000 0000</footer>\n<script>var s = '<p>no</p>';</script>\n</body></html>";
}

function rezaiEdit(array $more): array
{
    return ['page' => 'index.html', 'kind' => 'text'] + $more;
}

it('numbers only the words and pictures a person can see', function () {
    $page = $this->get("/api/rezai-preview/{$this->project->preview_token}/index.html?edit=1")->assertOk()
        ->assertHeader('Content-Security-Policy')->getContent();
    expect($page)->toContain('<!--rzt:0-->Braids &amp; beauty')->toContain('<!--rzt:2-->open')->toContain('<!--rzt:4-->Call 0800')
        ->toContain('<img data-rz-img="0" class="hero"')->toContain('rz: "pick"')
        ->not->toContain('<!--rzt:5-->')->not->toContain('<!--rzt:0--><title');
});

it('changes the words that were tapped, keeps everything else, and costs no build', function () {
    $id = $this->project->id;
    $this->postJson("/api/me/rezai/{$id}/edit", rezaiEdit(['index' => 0, 'was' => 'Braids & beauty', 'text' => 'Braids <3 & more']))
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.left_today', 5);
    expect(File::get($this->project->folder(2).'/index.html'))->toBe(str_replace('Braids &amp; beauty', 'Braids &lt;3 &amp; more', rezaiEditPage()))
        ->and(File::get($this->project->folder(1).'/index.html'))->toBe(rezaiEditPage());

    // The next hand change joins the same version, and one undo takes both back.
    $this->postJson("/api/me/rezai/{$id}/edit", rezaiEdit(['index' => 4, 'was' => 'Call 0800 000 0000', 'text' => 'Call 0901', 'everywhere' => true]))
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.messages.0.text', 'You changed 2 things yourself.');
    expect(File::get($this->project->folder(2).'/about.html'))->toContain('Call 0901');
    $this->postJson("/api/me/rezai/{$id}/undo")->assertOk()->assertJsonPath('data.version', 1);
});

it('refuses a change to a page that has moved on', function () {
    $id = $this->project->id;
    $this->postJson("/api/me/rezai/{$id}/edit", rezaiEdit(['index' => 0, 'was' => 'Something else', 'text' => 'New']))->assertStatus(422);
    $this->postJson("/api/me/rezai/{$id}/edit", rezaiEdit(['page' => '../x.html', 'index' => 0, 'was' => 'a', 'text' => 'New']))->assertStatus(422);
    $this->project->update(['status' => 'working']);
    $this->postJson("/api/me/rezai/{$id}/edit", rezaiEdit(['index' => 0, 'was' => 'Braids & beauty', 'text' => 'New']))->assertStatus(422);
    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/me/rezai/{$id}/edit", rezaiEdit(['index' => 0, 'was' => 'Braids & beauty', 'text' => 'New']))->assertNotFound();
});

it('puts their own photo in place of a picture', function () {
    $photo = Pictures::keep($this->user->id, UploadedFile::fake()->image('me.jpg', 400, 300));
    $this->postJson("/api/me/rezai/{$this->project->id}/edit", ['page' => 'index.html', 'kind' => 'image', 'index' => 0, 'was' => 'images/a.jpg', 'photo' => $photo])->assertOk();
    $name = Pictures::name(Pictures::find($this->user->id, $photo));
    $page = File::get($this->project->folder(2).'/index.html');
    expect($page)->toContain('<img class="hero" src="'.$name.'" alt="Hair">')->not->toContain('<source')
        ->and(File::exists($this->project->folder(2).'/'.$name))->toBeTrue();
});
