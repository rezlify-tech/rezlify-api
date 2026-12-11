<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Hush as a store design', function () {
    expect(SiteTemplates::has('hush'))->toBeTrue()
        ->and(SiteTemplates::category('hush'))->toBe('Food & drink')
        ->and(SiteTemplates::startable())->toContain('hush');
});

it('starts Hush with a menu and only valid section types', function () {
    $pages = SiteStarter::pages('hush');
    expect(array_column($pages, 'key'))->toBe(['home', 'menu', 'about', 'faq', 'contact']);

    $types = array_map(fn ($s) => $s[0], $pages[0]['sections']);
    expect($types)->toContain('hero', 'categories', 'products', 'steps', 'reviews');

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }
});

it('seeds the Hush pages and sections on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hush', 'mode' => 'light', 'title' => 'Kaito Kitchen', 'name' => 'hush'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(5)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'products')->exists())->toBeTrue();
});

it('starts Hush with the plate hero, and the full menu on its own page so "See the menu" goes there', function () {
    $pages = SiteStarter::pages('hush');
    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('plate');

    $counts = [];
    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type, , $content]) {
            if ($type === 'products') {
                $counts[$page['key']] = $content['count'];
            }
        }
    }
    expect($counts['menu'])->toBeGreaterThan($counts['home']);
});
