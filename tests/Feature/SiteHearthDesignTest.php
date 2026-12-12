<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists Hearth under Church', function () {
    expect(SiteTemplates::has('hearth'))->toBeTrue()
        ->and(SiteTemplates::category('hearth'))->toBe('Church')
        ->and(SiteTemplates::startable())->toContain('hearth');
});

it('starts Hearth with seven pages and only valid section types', function () {
    $pages = SiteStarter::pages('hearth');
    expect(array_column($pages, 'key'))->toBe(['home', 'about', 'messages', 'groups', 'events', 'give', 'visit']);

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }

    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('tilted');
});

it('fills Hearth with sample messages, events and teams the owner can replace', function () {
    $home = SiteStarter::pages('hearth')[0]['sections'];
    $byType = [];
    foreach ($home as [$type, , $content]) {
        $byType[$type] = $content;
    }

    expect($byType['sermons']['items'])->toHaveCount(4)
        ->and($byType['sermons']['items'][0])->toHaveKeys(['title', 'speaker', 'date', 'length', 'photo', 'videoUrl', 'audioUrl'])
        ->and($byType['events']['items'])->not->toBeEmpty()
        ->and($byType['ministries']['items'])->toHaveCount(6)
        ->and($byType['steps']['items'])->toHaveCount(6);
});

it('seeds the Hearth pages on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'dark', 'title' => 'Hearth Church', 'name' => 'hc'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(7);
});

it('shows Hearth in the design preview', function () {
    $preview = SiteTemplates::preview('hearth', 'light');

    expect($preview['template_key'])->toBe('hearth')
        ->and($preview['mode'])->toBe('light')
        ->and($preview['pages'])->not->toBeEmpty();
});
