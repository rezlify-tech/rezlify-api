<?php

use App\Models\User;
use App\Support\SiteFooter;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('knows the follow us section', function () {
    expect(SiteSectionTypes::TYPES)->toContain('social');
});

it('gives Hearth a call to action banner near the bottom of its home page', function () {
    $home = collect(SiteStarter::pages('hearth'))->firstWhere('key', 'home');
    $banner = collect($home['sections'])->first(fn ($section) => $section[0] === 'cta');

    expect($banner)->not->toBeNull()
        ->and($banner[1])->toBe('banner')
        ->and($banner[2])->toHaveKeys(['title', 'text', 'buttonLabel']);
});

it('keeps a footer style only when it is not the usual columns', function () {
    expect(SiteFooter::clean(['layout' => 'centered']))->toBe(['layout' => 'centered'])
        ->and(SiteFooter::clean(['layout' => 'big']))->toBe(['layout' => 'big'])
        ->and(SiteFooter::clean(['layout' => 'columns']))->toBeNull()
        ->and(SiteFooter::clean(['layout' => 'wild']))->toBeNull();
});

it('lets the owner choose a footer style and rejects an unknown one', function () {
    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Hearth Church'])->assertCreated();

    $this->patchJson('/api/me/site', ['footer' => ['layout' => 'centered']])->assertOk()->assertJsonPath('data.footer.layout', 'centered');
    $this->patchJson('/api/me/site', ['footer' => ['layout' => 'wild']])->assertStatus(422);
});
