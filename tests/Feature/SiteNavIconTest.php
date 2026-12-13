<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function siShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'si'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    foreach ([['home', '', 'Home'], ['give', 'give', 'Giving']] as $i => [$key, $slug, $title]) {
        $site->pages()->create(['key' => $key, 'slug' => $slug, 'title' => $title, 'position' => $i, 'is_visible' => true, 'show_in_menu' => true]);
    }
    Sanctum::actingAs($user);

    return $site;
}

it('saves the phone menu style and the icon chosen for each item', function () {
    $site = siShop();

    $this->patchJson('/api/me/site', ['nav' => ['mobile' => 'bottom', 'items' => [
        ['kind' => 'page', 'page' => 'home', 'icon' => 'home'],
        ['kind' => 'page', 'page' => 'give', 'icon' => 'heart'],
        ['kind' => 'link', 'label' => 'Chat', 'link' => 'rezlify:whatsapp'],
    ]]])->assertOk()
        ->assertJsonPath('data.nav.mobile', 'bottom')
        ->assertJsonPath('data.nav.items.1.icon', 'heart');

    expect($site->fresh()->nav['items'][2])->not->toHaveKey('icon');
});

it('does not store the usual phone menu', function () {
    $site = siShop();
    $this->patchJson('/api/me/site', ['nav' => ['mobile' => 'drawer']])->assertOk();

    $this->patchJson('/api/me/site', ['nav' => ['mobile' => 'strip']])->assertOk()->assertJsonPath('data.nav', null);
    expect($site->fresh()->nav)->toBeNull();
});

it('refuses a phone menu style that does not exist and an icon that is not a plain word', function () {
    siShop();

    $this->patchJson('/api/me/site', ['nav' => ['mobile' => 'sideways']])->assertStatus(422);
    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'page', 'page' => 'home', 'icon' => '<script>']]]])->assertStatus(422);
});
