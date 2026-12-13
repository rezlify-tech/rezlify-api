<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function slShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'sl'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0, 'is_visible' => true, 'show_in_menu' => true]);
    Sanctum::actingAs($user);

    return $site;
}

it('saves a menu style without any menu items', function () {
    $site = slShop();

    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'split']])->assertOk()->assertJsonPath('data.nav.layout', 'split');

    expect($site->fresh()->nav)->toBe(['layout' => 'split'])
        ->and($site->fresh()->snapshot()['nav']['layout'])->toBe('split');
});

it('does not store the usual style', function () {
    $site = slShop();
    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'pill']])->assertOk();

    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'classic']])->assertOk()->assertJsonPath('data.nav', null);
    expect($site->fresh()->nav)->toBeNull();
});

it('keeps the style when the items are saved and the items when the style changes', function () {
    $site = slShop();
    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'centered']])->assertOk();
    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'centered', 'items' => [['kind' => 'page', 'page' => 'home']]]])->assertOk();
    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'pill', 'items' => $site->fresh()->nav['items']]])->assertOk();

    expect($site->fresh()->nav['layout'])->toBe('pill')->and($site->fresh()->nav['items'])->toHaveCount(1);
});

it('refuses a style that does not exist', function () {
    slShop();

    $this->patchJson('/api/me/site', ['nav' => ['layout' => 'sideways']])->assertStatus(422);
});
