<?php

use App\Models\User;
use App\Support\SiteStarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('gives Hearth a top bar message on its welcome that the owner can change or clear', function () {
    $home = collect(SiteStarter::pages('hearth'))->firstWhere('key', 'home');
    $hero = collect($home['sections'])->first(fn ($section) => $section[0] === 'hero');

    expect($hero[2])->toHaveKeys(['announcement', 'announcementLabel'])
        ->and($hero[2]['announcement'])->not->toBe('');
});

it('lets the owner clear the top bar message', function () {
    Sanctum::actingAs(User::factory()->create());
    $site = $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Hearth Church'])->assertCreated()->json('data');

    $hero = collect($site['pages'][0]['sections'])->firstWhere('type', 'hero');

    $response = $this->patchJson("/api/me/site/sections/{$hero['id']}", ['content' => ['announcement' => ''] + $hero['content']])->assertOk();

    expect((string) $response->json('data.pages.0.sections.0.content.announcement'))->toBe('');
});
