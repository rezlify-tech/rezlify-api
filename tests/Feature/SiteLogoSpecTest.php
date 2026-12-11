<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function slsShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'anchor', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'sls'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('has no logo recipe until one is made', function () {
    slsShop();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.logo_spec', null);
});

it('saves the recipe with the logo and gives it back', function () {
    $site = slsShop();
    $spec = ['v' => 2, 'mark' => 'letter', 'letter' => 'Z', 'shape' => 'hexagon', 'shapeColor' => '#054F31', 'text' => 'Zuri'];

    $this->patchJson('/api/me/site', ['logo_path' => 'https://cdn.example.com/logo.png', 'logo_spec' => $spec])
        ->assertOk()
        ->assertJsonPath('data.logo_spec.letter', 'Z')
        ->assertJsonPath('data.logo_spec.shape', 'hexagon');

    expect($site->fresh()->logo_spec['shapeColor'])->toBe('#054F31');
});

it('clears the recipe when the logo goes', function () {
    $site = slsShop();
    $this->patchJson('/api/me/site', ['logo_path' => 'https://cdn.example.com/logo.png', 'logo_spec' => ['v' => 2, 'text' => 'Zuri']])->assertOk();

    $this->patchJson('/api/me/site', ['logo_path' => null, 'logo_spec' => null])->assertOk()
        ->assertJsonPath('data.logo_spec', null);
    expect($site->fresh()->logo_spec)->toBeNull();
});

it('keeps the recipe when other settings change', function () {
    slsShop();
    $this->patchJson('/api/me/site', ['logo_spec' => ['v' => 2, 'text' => 'Zuri']])->assertOk();

    $this->patchJson('/api/me/site', ['title' => 'Zuri Furniture'])->assertOk()
        ->assertJsonPath('data.logo_spec.text', 'Zuri');
});

it('refuses a recipe that is not a list of settings', function () {
    slsShop();

    $this->patchJson('/api/me/site', ['logo_spec' => 'not a list'])->assertUnprocessable();
});
