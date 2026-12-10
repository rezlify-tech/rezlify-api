<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Home as a store design', function () {
    expect(SiteTemplates::has('home'))->toBeTrue()
        ->and(SiteTemplates::category('home'))->toBe('Store')
        ->and(SiteTemplates::startable())->toContain('home');
});

it('starts Home with the whole shop on the home page and only valid section types', function () {
    $pages = SiteStarter::pages('home');
    expect(array_column($pages, 'key'))->toBe(['home', 'shop', 'about', 'delivery', 'reviews', 'faq', 'contact']);

    $types = array_map(fn ($s) => $s[0], $pages[0]['sections']);
    expect($types)->toContain('hero', 'categories', 'products', 'promos', 'sale', 'logos');

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }
});

it('seeds the Home pages and sections on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'home', 'mode' => 'light', 'title' => 'Casa', 'name' => 'casa'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(7)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'products')->exists())->toBeTrue();
});
