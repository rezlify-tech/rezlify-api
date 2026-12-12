<?php

use App\Support\SiteStarter;
use App\Support\SiteTemplates;

function lumenHome(): array
{
    $home = collect(SiteStarter::pages('lumen'))->firstWhere('key', 'home');

    return $home['sections'];
}

function hearthHomeTypes(): array
{
    $home = collect(SiteStarter::pages('hearth'))->firstWhere('key', 'home');

    return array_unique(array_column($home['sections'], 0));
}

it('lists Lumen as a church design in the picker', function () {
    $church = collect(SiteTemplates::catalogue()['templates'])->firstWhere('key', 'lumen');

    expect($church)->not->toBeNull()
        ->and($church['name'])->toBe('Lumen')
        ->and($church['category'])->toBe('Church')
        ->and(SiteStarter::has('lumen'))->toBeTrue()
        ->and(SiteTemplates::preview('lumen', 'dark')['mode'])->toBe('dark')
        ->and(SiteTemplates::preview('lumen')['mode'])->toBe('light');
});

it('has every kind of section Hearth has, so a church loses nothing by choosing it', function () {
    $lumen = array_unique(array_column(lumenHome(), 0));

    expect(array_diff(hearthHomeTypes(), $lumen))->toBe([]);

    foreach (['books', 'albums', 'social', 'signup', 'cta', 'sermons', 'events', 'faq', 'reviews', 'ministries', 'team', 'booking', 'give'] as $type) {
        expect($lumen)->toContain($type);
    }
});

it('starts with the latest-message welcome, icon tabs, a sliding events row and a split pastors section', function () {
    $sections = lumenHome();
    $variant = fn (string $type) => array_values(array_unique(array_column(array_filter($sections, fn ($s) => $s[0] === $type), 1)));

    expect($sections[0][0])->toBe('hero')
        ->and($sections[0][1])->toBe('message')
        ->and($sections[0][2]['announcement'])->not->toBe('')
        ->and($variant('ministries'))->toBe(['icons'])
        ->and($variant('events'))->toBe(['float'])
        ->and($variant('team'))->toBe(['split'])
        ->and($variant('faq'))->toContain('carousel')->toContain('list');
});

it('follows the order of the design: welcome, mission, ways to get involved, then events and pastors', function () {
    $types = array_column(lumenHome(), 0);

    expect(array_slice($types, 0, 3))->toBe(['hero', 'about', 'ministries'])
        ->and(array_search('events', $types, true))->toBeLessThan(array_search('team', $types, true));
});

it('comes with sample sermons, events, groups, books, stories and beliefs, not empty boxes', function () {
    $by = fn (string $type, string $variant) => collect(lumenHome())->first(fn ($s) => $s[0] === $type && $s[1] === $variant)[2]['items'];

    expect(count($by('sermons', 'grid')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('events', 'float')))->toBeGreaterThanOrEqual(4)
        ->and(count($by('ministries', 'icons')))->toBeGreaterThanOrEqual(4)
        ->and(count($by('books', 'shelf')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('reviews', 'quote')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('faq', 'carousel')))->toBeGreaterThanOrEqual(5)
        ->and($by('sermons', 'grid')[0]['title'])->not->toBe('')
        ->and($by('ministries', 'icons')[0]['icon'])->not->toBe('')
        ->and($by('events', 'float')[0]['name'])->not->toBe('');
});

it('keeps all seven pages and each page has sections', function () {
    $pages = SiteStarter::pages('lumen');

    expect(array_column($pages, 'key'))->toBe(['home', 'about', 'messages', 'groups', 'events', 'give', 'visit']);

    foreach ($pages as $page) {
        expect($page['sections'])->not->toBeEmpty();
    }
});
