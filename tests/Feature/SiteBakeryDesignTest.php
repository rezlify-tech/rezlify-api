<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Bakery as a store design', function () {
    expect(SiteTemplates::has('bakery'))->toBeTrue()
        ->and(SiteTemplates::category('bakery'))->toBe('Food & drink')
        ->and(SiteTemplates::startable())->toContain('bakery');
});

it('starts Bakery with a shop and only valid section types', function () {
    $pages = SiteStarter::pages('bakery');
    expect(array_column($pages, 'key'))->toBe(['home', 'shop', 'about', 'faq', 'contact']);

    $types = array_map(fn ($s) => $s[0], $pages[0]['sections']);
    expect($types)->toContain('hero', 'categories', 'products', 'steps', 'reviews');

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }
});

it('seeds the Bakery pages on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'bakery', 'mode' => 'light', 'title' => 'Sweet Tolu', 'name' => 'bk'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(5)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'products')->exists())->toBeTrue();
});

it('starts Bakery with the split hero and the full shop on its own page', function () {
    $pages = SiteStarter::pages('bakery');
    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('split');

    $counts = [];
    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type, , $content]) {
            if ($type === 'products') {
                $counts[$page['key']] = $content['count'];
            }
        }
    }
    expect($counts['shop'])->toBeGreaterThan($counts['home']);
});
