<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteNav;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function slkShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'sk'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0, 'is_visible' => true, 'show_in_menu' => true]);
    Sanctum::actingAs($user);

    return $site;
}

it('keeps a tint with its strength and frost, and the other looks that were chosen', function () {
    $clean = SiteNav::clean([
        'bg' => 'tint', 'tint' => '#1F3D36', 'strength' => 55, 'blur' => true, 'ink' => '#FFFFFF', 'btn' => '#dc2626',
        'height' => 'roomy', 'size' => 'lg', 'caps' => 'off', 'edge' => 'shadow', 'sticky' => true,
    ]);

    expect($clean)->toBe([
        'bg' => 'tint', 'tint' => '#1f3d36', 'strength' => 55, 'blur' => true, 'ink' => '#ffffff', 'btn' => '#dc2626',
        'height' => 'roomy', 'size' => 'lg', 'caps' => 'off', 'edge' => 'shadow', 'sticky' => true,
    ]);
});

it('drops colours and choices that are not allowed, and the tint when the bar is not tinted', function () {
    expect(SiteNav::clean(['bg' => 'clear', 'tint' => '#123456', 'strength' => 40, 'blur' => true]))->toBe(['bg' => 'clear']);
    expect(SiteNav::clean(['ink' => 'red; background:url(x)', 'btn' => '#12345', 'height' => 'huge', 'size' => 'xl', 'caps' => 'maybe', 'edge' => 'glow', 'sticky' => 'yes']))->toBeNull();
    expect(SiteNav::clean(['bg' => 'tint', 'tint' => '#123456', 'strength' => 5]))->toBe(['bg' => 'tint', 'tint' => '#123456']);
});

it('saves the look through the site and gives it back', function () {
    slkShop();

    $this->patchJson('/api/me/site', ['nav' => ['bg' => 'tint', 'tint' => '#111111', 'strength' => 60, 'ink' => '#ffffff', 'sticky' => true, 'height' => 'slim']])->assertOk();
    $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.nav.tint', '#111111')
        ->assertJsonPath('data.nav.strength', 60)
        ->assertJsonPath('data.nav.sticky', true)
        ->assertJsonPath('data.nav.height', 'slim');
});

it('refuses a colour that is not six hex digits', function () {
    slkShop();

    $this->patchJson('/api/me/site', ['nav' => ['ink' => 'red']])->assertStatus(422);
    $this->patchJson('/api/me/site', ['nav' => ['strength' => 500]])->assertStatus(422);
});
