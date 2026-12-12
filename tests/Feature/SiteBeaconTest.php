<?php

use App\Support\SiteStarter;
use App\Support\SiteTemplates;

function beaconHomeSections(): array
{
    $home = collect(SiteStarter::pages('beacon'))->firstWhere('key', 'home');

    return $home['sections'];
}

function hearthTypesForBeacon(): array
{
    $home = collect(SiteStarter::pages('hearth'))->firstWhere('key', 'home');

    return array_unique(array_column($home['sections'], 0));
}

it('lists Beacon as a church design in the picker', function () {
    $church = collect(SiteTemplates::catalogue()['templates'])->firstWhere('key', 'beacon');

    expect($church)->not->toBeNull()
        ->and($church['name'])->toBe('Beacon')
        ->and($church['category'])->toBe('Church')
        ->and(SiteStarter::has('beacon'))->toBeTrue()
        ->and(SiteTemplates::preview('beacon', 'dark')['mode'])->toBe('dark')
        ->and(SiteTemplates::preview('beacon')['mode'])->toBe('light');
});

it('has every kind of section Hearth has, so a church loses nothing by choosing it', function () {
    $beacon = array_unique(array_column(beaconHomeSections(), 0));

    expect(array_diff(hearthTypesForBeacon(), $beacon))->toBe([]);

    foreach (['books', 'albums', 'social', 'signup', 'cta', 'sermons', 'events', 'faq', 'reviews', 'ministries', 'team', 'booking', 'give'] as $type) {
        expect($beacon)->toContain($type);
    }
});

it('starts with the dark welcome, then events, the mission words and the latest sermon', function () {
    $sections = beaconHomeSections();
    $variant = fn (string $type) => array_values(array_unique(array_column(array_filter($sections, fn ($s) => $s[0] === $type), 1)));

    expect($sections[0][0])->toBe('hero')
        ->and($sections[0][1])->toBe('night')
        ->and($sections[0][2]['announcement'])->not->toBe('')
        ->and(array_slice(array_column($sections, 0), 0, 4))->toBe(['hero', 'events', 'about', 'sermons'])
        ->and($variant('about'))->toBe(['marquee'])
        ->and($variant('ministries'))->toBe(['names'])
        ->and($variant('sermons'))->toBe(['latest', 'list'])
        ->and($variant('faq'))->toContain('carousel')->toContain('list');
});

it('comes with sample sermons, events, groups, books, stories and beliefs, not empty boxes', function () {
    $by = fn (string $type, string $variant) => collect(beaconHomeSections())->first(fn ($s) => $s[0] === $type && $s[1] === $variant)[2]['items'];

    expect(count($by('sermons', 'latest')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('events', 'three')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('ministries', 'names')))->toBe(4)
        ->and(count($by('books', 'shelf')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('reviews', 'quote')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('faq', 'carousel')))->toBeGreaterThanOrEqual(5)
        ->and($by('sermons', 'latest')[0]['title'])->not->toBe('')
        ->and($by('ministries', 'names')[0]['name'])->not->toBe('');
});

it('keeps all seven pages, each with sections, and lists messages plainly away from the home page', function () {
    $pages = SiteStarter::pages('beacon');

    expect(array_column($pages, 'key'))->toBe(['home', 'about', 'messages', 'groups', 'events', 'give', 'visit']);

    foreach ($pages as $page) {
        expect($page['sections'])->not->toBeEmpty();
        if ($page['key'] === 'home') {
            continue;
        }
        foreach ($page['sections'] as $section) {
            if ($section[0] === 'sermons') {
                expect($section[1])->toBe('list');
            }
        }
    }
});
