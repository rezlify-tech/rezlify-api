<?php

use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-sections-'.uniqid();
    config(['rezai.path' => $this->root]);
    Sanctum::actingAs($this->user = User::factory()->create());
    $this->project = RezaiProject::create(['user_id' => $this->user->id, 'title' => 'Sela', 'preview_token' => str_repeat('a', 40), 'status' => 'ready', 'version' => 1, 'messages' => []]);
    File::ensureDirectoryExists($this->project->folder(1));
    File::put($this->project->folder(1).'/index.html', <<<'HTML'
    <!doctype html><html><head><title>Sela</title></head><body>
    <header><ul><li><a href="#prices">Prices</a></li><li><a href="#hello">Home</a></li></ul></header>
    <main>
      <section id="hello"><h1>Braids that<br>last</h1><div><img src="a.jpg" alt=""></div></section>
      <!-- <section>not real</section> -->
      <section id="prices"><h2>Our prices</h2><div><div>One</div></div></section>
      <div class="visit"><p>Find us in Akure</p></div>
    </main>
    <footer><a href="index.html#prices">See prices</a></footer></body></html>
    HTML);
    File::put($this->project->folder(1).'/about.html', '<body><header><a href="index.html#prices">Prices</a></header><section><h2>About</h2></section><footer></footer></body>');
});

afterEach(fn () => File::deleteDirectory($this->root));

it('lists the sections of each page, moves them and removes one with its menu links', function () {
    $url = "/api/me/rezai/{$this->project->id}/sections";
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.page', 'index.html')
        ->assertJsonPath('data.0.sections.0.label', 'Braids that last')->assertJsonPath('data.0.sections.1.label', 'Our prices')
        ->assertJsonPath('data.0.sections.2.label', 'Find us in Akure')->assertJsonCount(3, 'data.0.sections')
        ->assertJsonPath('data.1.sections.0.label', 'About')->assertJsonCount(1, 'data.1.sections');

    $this->postJson($url, ['page' => 'index.html', 'action' => 'up', 'index' => 1, 'was' => 'Our prices'])->assertOk()->assertJsonPath('data.version', 2);
    $this->getJson($url)->assertJsonPath('data.0.sections.0.label', 'Our prices')->assertJsonPath('data.0.sections.1.label', 'Braids that last');

    $this->postJson($url, ['page' => 'index.html', 'action' => 'remove', 'index' => 0, 'was' => 'Our prices'])->assertOk()->assertJsonPath('data.version', 2);
    $this->getJson($url)->assertJsonCount(2, 'data.0.sections');
    $home = File::get($this->project->fresh()->folder(2).'/index.html');
    expect($home)->not->toContain('#prices')->toContain('href="#hello"')->toContain('<!-- <section>not real</section> -->')->toContain('<footer>');
    expect(File::get($this->project->fresh()->folder(2).'/about.html'))->not->toContain('#prices');

    // Undo puts the page back as the AI wrote it.
    $this->postJson("/api/me/rezai/{$this->project->id}/undo")->assertOk()->assertJsonPath('data.version', 1);
    $this->getJson($url)->assertJsonCount(3, 'data.0.sections');
});

it('keeps the last section, refuses a stale page and other people', function () {
    $url = "/api/me/rezai/{$this->project->id}/sections";
    $this->postJson($url, ['page' => 'about.html', 'action' => 'remove', 'index' => 0, 'was' => 'About'])->assertStatus(422);
    $this->postJson($url, ['page' => 'index.html', 'action' => 'remove', 'index' => 0, 'was' => 'Something else'])->assertStatus(422);
    Sanctum::actingAs(User::factory()->create());
    $this->getJson($url)->assertNotFound();
});
