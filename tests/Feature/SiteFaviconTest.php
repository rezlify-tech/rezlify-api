<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sfavShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'anchor', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'sfv'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('has no browser icon until the owner picks one', function () {
    $site = sfavShop();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.favicon_path', null);
    expect($site->snapshot()['favicon_path'])->toBeNull();
});

it('saves a browser icon and clears it again', function () {
    $site = sfavShop();

    $this->patchJson('/api/me/site', ['favicon_path' => 'https://cdn.example.com/icon.png'])
        ->assertOk()->assertJsonPath('data.favicon_path', 'https://cdn.example.com/icon.png');
    expect($site->fresh()->snapshot()['favicon_path'])->toBe('https://cdn.example.com/icon.png');

    $this->patchJson('/api/me/site', ['favicon_path' => null])->assertOk()->assertJsonPath('data.favicon_path', null);
    expect($site->fresh()->favicon_path)->toBeNull();
});

it('keeps the browser icon when other settings change', function () {
    $site = sfavShop();
    $this->patchJson('/api/me/site', ['favicon_path' => 'https://cdn.example.com/icon.png'])->assertOk();

    $this->patchJson('/api/me/site', ['title' => 'Zuri Furniture'])->assertOk()
        ->assertJsonPath('data.favicon_path', 'https://cdn.example.com/icon.png');
});

it('does not take a browser icon from someone else\'s request body shape', function () {
    sfavShop();

    $this->patchJson('/api/me/site', ['favicon_path' => ['not', 'text']])->assertUnprocessable();
});
