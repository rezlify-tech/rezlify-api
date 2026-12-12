<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function menuSite(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'md'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    foreach ([['home', ''], ['about', 'about'], ['beliefs', 'beliefs'], ['team', 'team'], ['visit', 'visit']] as $i => [$key, $slug]) {
        $site->pages()->create(['key' => $key, 'slug' => $slug, 'title' => ucfirst($key), 'position' => $i]);
    }
    Sanctum::actingAs($user);

    return $site;
}

function menuPageId(Site $site, string $key): int
{
    return $site->pages()->where('key', $key)->value('id');
}

it('puts a page under another one and shows it in the editor and to the public', function () {
    $site = menuSite();

    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'beliefs'), ['menu_parent' => 'about'])->assertOk();

    $page = collect($this->getJson('/api/me/site')->assertOk()->json('data.pages'))->firstWhere('key', 'beliefs');
    expect($page['menu_parent'])->toBe('about');

    $tree = collect($site->fresh()->visibleTree())->firstWhere('key', 'beliefs');
    expect($tree['menu_parent'])->toBe('about');
});

it('takes a page back out to the top of the menu', function () {
    $site = menuSite();
    $id = menuPageId($site, 'beliefs');

    $this->patchJson('/api/me/site/pages/'.$id, ['menu_parent' => 'about'])->assertOk();
    $this->patchJson('/api/me/site/pages/'.$id, ['menu_parent' => null])->assertOk();

    expect($site->pages()->where('key', 'beliefs')->value('menu_parent'))->toBeNull();
});

it('allows one level only, and never the home page or itself', function () {
    $site = menuSite();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'beliefs'), ['menu_parent' => 'about'])->assertOk();

    // A page already under another cannot be a parent.
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'team'), ['menu_parent' => 'beliefs'])->assertUnprocessable();
    // A page with pages under it cannot go under another page.
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'about'), ['menu_parent' => 'visit'])->assertUnprocessable();
    // Not itself, not the home page, not a page that does not exist.
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'team'), ['menu_parent' => 'team'])->assertUnprocessable();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'team'), ['menu_parent' => 'home'])->assertUnprocessable();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'team'), ['menu_parent' => 'nope'])->assertUnprocessable();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'home'), ['menu_parent' => 'about'])->assertUnprocessable();
});

it('lets the pages under a removed page go back to the top of the menu', function () {
    $site = menuSite();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'beliefs'), ['menu_parent' => 'about'])->assertOk();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'team'), ['menu_parent' => 'about'])->assertOk();

    $this->deleteJson('/api/me/site/pages/'.menuPageId($site, 'about'))->assertOk();

    expect($site->pages()->whereNotNull('menu_parent')->count())->toBe(0);
});

it('keeps the menu structure in a design backup', function () {
    $site = menuSite();
    $this->patchJson('/api/me/site/pages/'.menuPageId($site, 'beliefs'), ['menu_parent' => 'about'])->assertOk();

    $backup = $site->fresh()->designBackup();
    expect(collect($backup['pages'])->firstWhere('key', 'beliefs')['menu_parent'])->toBe('about');

    $site->fresh()->restorePages($backup['pages']);
    expect($site->pages()->where('key', 'beliefs')->value('menu_parent'))->toBe('about');
});
