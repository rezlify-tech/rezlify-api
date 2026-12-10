<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Tech as a store design', function () {
    expect(SiteTemplates::has('tech'))->toBeTrue()
        ->and(SiteTemplates::category('tech'))->toBe('Store')
        ->and(SiteTemplates::startable())->toContain('tech');
});

it('starts Tech with the whole shop on the home page and only valid section types', function () {
    $pages = SiteStarter::pages('tech');
    expect(array_column($pages, 'key'))->toBe(['home', 'shop', 'about', 'delivery', 'reviews', 'faq', 'contact']);

    $types = array_map(fn ($s) => $s[0], $pages[0]['sections']);
    expect($types)->toContain('hero', 'categories', 'products', 'promos', 'sale', 'logos');

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }
});

it('seeds the Tech pages and sections on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'tech', 'mode' => 'light', 'title' => 'Gadget', 'name' => 'casa'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(7)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'products')->exists())->toBeTrue();
});

it('starts Tech with a slider hero that has three slides', function () {
    $hero = SiteStarter::pages('tech')[0]['sections'][0];

    expect($hero[0])->toBe('hero')
        ->and($hero[1])->toBe('slider')
        ->and($hero[2]['items'])->toHaveCount(3);
});
