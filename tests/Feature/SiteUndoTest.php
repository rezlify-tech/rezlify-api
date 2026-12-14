<?php

use App\Models\Site;
use App\Models\SiteSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function udSite($t): array
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'ud'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    return [$site, $page];
}

function udAdd($t, $page, string $type): void
{
    $t->postJson("/api/me/site/pages/{$page->id}/sections", ['type' => $type, 'variant' => 'default', 'content' => ['title' => 'Hello']])->assertCreated();
}

it('has nothing to undo or redo on a fresh website', function () {
    udSite($this);

    $this->postJson('/api/me/site/undo')->assertUnprocessable();
    $this->postJson('/api/me/site/redo')->assertUnprocessable();
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.history', ['undo' => 0, 'redo' => 0]);
});

it('undoes and redoes adding a section', function () {
    [$site, $page] = udSite($this);
    $this->postJson("/api/me/site/pages/{$page->id}/sections", ['type' => 'categories', 'variant' => 'default', 'content' => ['title' => 'Hello']])
        ->assertCreated()->assertJsonPath('data.history.undo', 1);
    expect(SiteSection::count())->toBe(1);

    $this->postJson('/api/me/site/undo')->assertOk()->assertJsonPath('data.history', ['undo' => 0, 'redo' => 1]);
    expect(SiteSection::count())->toBe(0);

    $this->postJson('/api/me/site/redo')->assertOk()->assertJsonPath('data.history', ['undo' => 1, 'redo' => 0]);
    expect(SiteSection::pluck('type')->all())->toBe(['categories']);
});

it('brings back a section that was deleted, with its words', function () {
    [$site, $page] = udSite($this);
    udAdd($this, $page, 'promos');
    $id = SiteSection::firstOrFail()->id;

    $this->deleteJson("/api/me/site/sections/{$id}")->assertOk();
    expect(SiteSection::count())->toBe(0);

    $this->postJson('/api/me/site/undo')->assertOk();
    expect(SiteSection::count())->toBe(1)->and(SiteSection::firstOrFail()->content['title'])->toBe('Hello');
});

it('counts typing in the same section as one step', function () {
    [$site, $page] = udSite($this);
    udAdd($this, $page, 'sale');
    $id = SiteSection::firstOrFail()->id;

    $this->patchJson("/api/me/site/sections/{$id}", ['content' => ['title' => 'One']])->assertOk();
    $this->patchJson("/api/me/site/sections/{$id}", ['content' => ['title' => 'Two']])->assertOk()->assertJsonPath('data.history.undo', 2);

    $this->postJson('/api/me/site/undo')->assertOk();
    expect(SiteSection::firstOrFail()->content['title'])->toBe('Hello');
});

it('forgets what could be redone once something new is changed', function () {
    [$site, $page] = udSite($this);
    udAdd($this, $page, 'logos');
    $this->postJson('/api/me/site/undo')->assertOk()->assertJsonPath('data.history.redo', 1);

    // Undo rebuilds the pages, so the page has a new id.
    $pageId = $site->pages()->firstOrFail()->id;
    $this->postJson("/api/me/site/pages/{$pageId}/sections", ['type' => 'sale', 'variant' => 'default', 'content' => ['title' => 'New']])
        ->assertCreated()->assertJsonPath('data.history.redo', 0);
});

it('does not keep a step for a change that was refused', function () {
    [$site, $page] = udSite($this);

    $this->postJson("/api/me/site/pages/{$page->id}/sections", ['type' => 'nonsense', 'variant' => 'default'])->assertUnprocessable();
    $this->getJson('/api/me/site')->assertJsonPath('data.history.undo', 0);
});

it('only undoes the website being worked on, and keeps its details', function () {
    [$site, $page] = udSite($this);
    $this->patchJson('/api/me/site', ['title' => 'Grace Chapel'])->assertOk();
    expect($site->fresh()->title)->toBe('Grace Chapel');

    $this->postJson('/api/me/site/undo')->assertOk();
    expect($site->fresh()->title)->toBe('Zuri')->and($site->fresh()->name)->toBe($site->name);
});
