<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function grainSite(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'dark', 'title' => 'Hearth Church', 'name' => 'gr'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('has no grain setting until the owner chooses one', function () {
    $site = grainSite();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.grain', null);
    expect($site->snapshot())->not->toHaveKey('grain');
});

it('saves off, subtle and film, and shows the choice to visitors once published', function () {
    $site = grainSite();

    foreach (['film', 'off', 'subtle'] as $choice) {
        $this->patchJson('/api/me/site', ['grain' => $choice])->assertOk()->assertJsonPath('data.grain', $choice);
        expect($site->fresh()->snapshot()['grain'])->toBe($choice);
    }
});

it('refuses a grain it does not have, and goes back to the default when cleared', function () {
    $site = grainSite();

    $this->patchJson('/api/me/site', ['grain' => 'heavy'])->assertUnprocessable();

    $this->patchJson('/api/me/site', ['grain' => 'film'])->assertOk();
    $this->patchJson('/api/me/site', ['grain' => null])->assertOk()->assertJsonPath('data.grain', null);
    expect($site->fresh()->snapshot())->not->toHaveKey('grain');
});

it('keeps the four old church designs out of the picker without breaking them', function () {
    $keys = array_column(SiteTemplates::catalogue()['templates'], 'key');

    expect($keys)->toContain('hearth')
        ->and($keys)->not->toContain('anchor')->not->toContain('grace')->not->toContain('shiloh')->not->toContain('haven')
        ->and(SiteTemplates::startable())->toContain('hearth')->not->toContain('grace')
        ->and(SiteTemplates::keys())->not->toContain('haven');

    // A website that already uses one of them still has its design.
    expect(SiteTemplates::has('anchor'))->toBeTrue()
        ->and(SiteTemplates::preview('grace'))->not->toBeNull();
});
