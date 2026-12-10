<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sfShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'anchor', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'sf'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('has no footer settings until the owner makes some', function () {
    $site = sfShop();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.footer', null);
    expect($site->snapshot())->not->toHaveKey('footer');
});

it('saves the footer colour, what shows, extra links and the copyright line', function () {
    $site = sfShop();

    $this->patchJson('/api/me/site', ['footer' => [
        'bg' => '#1b3a2d',
        'tagline' => 'Furniture made in Akure',
        'copyright' => '© 2026 Zuri Furniture Ltd',
        'show' => ['social' => false, 'menu' => true],
        'links' => [['label' => 'Privacy', 'url' => 'https://zuri.ng/privacy'], ['label' => '', 'url' => '']],
    ]])->assertOk()
        ->assertJsonPath('data.footer.bg', '#1B3A2D')
        ->assertJsonPath('data.footer.tagline', 'Furniture made in Akure')
        ->assertJsonPath('data.footer.show.social', false)
        ->assertJsonPath('data.footer.links.0.label', 'Privacy');

    $footer = $site->fresh()->footer;
    // Only what is switched off is kept, and the empty link row is dropped.
    expect($footer['show'])->toBe(['social' => false])->and($footer['links'])->toHaveCount(1);
    expect($site->fresh()->snapshot()['footer']['bg'])->toBe('#1B3A2D');
});

it('goes back to the design footer when everything is cleared', function () {
    $site = sfShop();
    $this->patchJson('/api/me/site', ['footer' => ['bg' => '#112233']])->assertOk();

    $this->patchJson('/api/me/site', ['footer' => ['bg' => null, 'tagline' => '', 'show' => ['menu' => true], 'links' => []]])->assertOk()->assertJsonPath('data.footer', null);
    expect($site->fresh()->footer)->toBeNull();
});

it('leaves the footer alone when other things are saved', function () {
    $site = sfShop();
    $this->patchJson('/api/me/site', ['footer' => ['bg' => '#112233']])->assertOk();

    $this->patchJson('/api/me/site', ['title' => 'Zuri Home'])->assertOk()->assertJsonPath('data.footer.bg', '#112233');
});

it('refuses a bad footer colour or a link that is not a web address', function () {
    sfShop();

    $this->patchJson('/api/me/site', ['footer' => ['bg' => 'green']])->assertUnprocessable()->assertJsonValidationErrors('footer.bg');
    $this->patchJson('/api/me/site', ['footer' => ['links' => [['label' => 'Run', 'url' => 'javascript:alert(1)']]]])->assertUnprocessable()->assertJsonValidationErrors('footer.links.0.url');
    $this->patchJson('/api/me/site', ['footer' => ['links' => array_fill(0, 7, ['label' => 'A', 'url' => 'https://a.ng'])]])->assertUnprocessable()->assertJsonValidationErrors('footer.links');
});
