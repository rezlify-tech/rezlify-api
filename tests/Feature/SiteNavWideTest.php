<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteNav;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('keeps an edge to edge bar and drops anything else', function () {
    expect(SiteNav::clean(['wide' => true]))->toBe(['wide' => true]);
    expect(SiteNav::clean(['wide' => false]))->toBeNull();
    expect(SiteNav::clean(['wide' => 'yes']))->toBeNull();
});

it('saves the edge to edge bar through the site and gives it back', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'sw'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    $this->patchJson('/api/me/site', ['nav' => ['wide' => true]])->assertOk();
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.nav.wide', true);
});
