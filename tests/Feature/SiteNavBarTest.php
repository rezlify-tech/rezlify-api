<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteNav;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sbShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'sb'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0, 'is_visible' => true, 'show_in_menu' => true]);
    Sanctum::actingAs($user);

    return $site;
}

it('keeps a see-through bar and drops the default', function () {
    expect(SiteNav::clean(['bg' => 'clear']))->toBe(['bg' => 'clear']);
    expect(SiteNav::clean(['bg' => 'solid']))->toBeNull();
    expect(SiteNav::clean(['bg' => 'glow']))->toBeNull();
});

it('saves the bar alongside the layout and the items, and gives them back', function () {
    $site = sbShop();

    $this->patchJson('/api/me/site', ['nav' => ['bg' => 'clear', 'layout' => 'pill', 'items' => [['kind' => 'page', 'page' => 'home']]]])->assertOk();

    expect($site->fresh()->nav['bg'])->toBe('clear');
    expect($site->fresh()->nav['layout'])->toBe('pill');
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.nav.bg', 'clear');
});

it('refuses a bar that does not exist', function () {
    sbShop();

    $this->patchJson('/api/me/site', ['nav' => ['bg' => 'neon']])->assertStatus(422);
});
