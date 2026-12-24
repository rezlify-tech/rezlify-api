<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Orbit under Services', function () {
    expect(SiteTemplates::has('orbit'))->toBeTrue()
        ->and(SiteTemplates::category('orbit'))->toBe('Services')
        ->and(SiteTemplates::startable())->toContain('orbit');
});

it('starts Orbit with its four pages and only valid section types', function () {
    $pages = SiteStarter::pages('orbit');
    expect(array_column($pages, 'key'))->toBe(['home', 'what-we-do', 'how-we-work', 'contact']);

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }

    expect(array_column($pages[1]['sections'], 1))->toBe(['intro', 'lead', 'titled', 'screens', 'centered']);

    expect(array_column($pages[2]['sections'], 1))->toBe(['intro', 'photos', 'centered']);

    expect(array_column($pages[3]['sections'], 1))->toBe(['card', 'lift', 'centered']);

    // Everything the design can show is on the home page from the start.
    expect(array_column($pages[0]['sections'], 0))->toBe(['hero', 'logos', 'services', 'about', 'text', 'about', 'cta', 'cta', 'signup']);

    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('slides');
});

it('seeds the Orbit pages on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'orbit', 'mode' => 'light', 'title' => 'Radius Tech', 'name' => 'or'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(4)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'services')->value('variant'))->toBe('showcase');
});
