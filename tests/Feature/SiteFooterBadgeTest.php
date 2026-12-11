<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sfbSite(string $name = 'badgeshop'): void
{
    Sanctum::actingAs(User::factory()->create());
    test()->postJson('/api/me/site', ['template_key' => 'anchor', 'title' => 'Zuri', 'name' => $name])->assertCreated();
}

it('has no badge settings until the owner sets some', function () {
    sfbSite();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.footer', null);
});

it('keeps the owner\'s own badge words and link, and shows them on the published website', function () {
    sfbSite();

    $this->patchJson('/api/me/site', ['footer' => ['badge' => ['text' => 'Built by Rhoda Web Studio', 'url' => 'https://rhoda.example.com']]])
        ->assertOk()
        ->assertJsonPath('data.footer.badge.text', 'Built by Rhoda Web Studio')
        ->assertJsonPath('data.footer.badge.url', 'https://rhoda.example.com');

    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/sites/badgeshop')->assertOk()->assertJsonPath('data.footer.badge.text', 'Built by Rhoda Web Studio');
});

it('lets the owner turn the badge off completely, for free', function () {
    sfbSite();

    $this->patchJson('/api/me/site', ['footer' => ['badge' => ['hide' => true, 'text' => 'ignored']]])
        ->assertOk()
        ->assertJsonPath('data.footer.badge.hide', true)
        ->assertJsonMissingPath('data.footer.badge.text');

    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/sites/badgeshop')->assertOk()->assertJsonPath('data.footer.badge.hide', true);
});

it('stores nothing when the badge is left as it is', function () {
    sfbSite();

    $this->patchJson('/api/me/site', ['footer' => ['badge' => ['text' => '  ', 'url' => '']]])->assertOk()->assertJsonPath('data.footer', null);
});

it('keeps the rest of the footer when the badge is saved', function () {
    sfbSite();

    $this->patchJson('/api/me/site', ['footer' => ['bg' => '#1b1d21', 'copyright' => 'Zuri Ltd', 'badge' => ['hide' => true]]])
        ->assertOk()
        ->assertJsonPath('data.footer.bg', '#1B1D21')
        ->assertJsonPath('data.footer.copyright', 'Zuri Ltd')
        ->assertJsonPath('data.footer.badge.hide', true);
});

it('refuses a badge link that is not a web address, and words that are too long', function () {
    sfbSite();

    $this->patchJson('/api/me/site', ['footer' => ['badge' => ['url' => 'javascript:alert(1)']]])->assertUnprocessable();
    $this->patchJson('/api/me/site', ['footer' => ['badge' => ['text' => str_repeat('a', 41)]]])->assertUnprocessable();
});
