<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Glow under Beauty & Fashion', function () {
    expect(SiteTemplates::has('glow'))->toBeTrue()
        ->and(SiteTemplates::category('glow'))->toBe('Beauty & Fashion')
        ->and(SiteTemplates::startable())->toContain('glow');
});

it('starts Glow with a shop and only valid section types', function () {
    $pages = SiteStarter::pages('glow');
    expect(array_column($pages, 'key'))->toBe(['home', 'shop', 'about', 'faq', 'contact']);

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }

    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('split');
});

it('seeds the Glow pages on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'glow', 'mode' => 'light', 'title' => 'Pure Glow', 'name' => 'gl'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(5)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'products')->exists())->toBeTrue();
});

it('has no leftover farm words in the Glow starter', function () {
    expect(json_encode(SiteStarter::pages('glow')))->not->toMatch('/aisle|harvest|farm/i');
});
