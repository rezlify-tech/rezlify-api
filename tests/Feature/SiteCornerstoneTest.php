<?php

use App\Support\SiteStarter;
use App\Support\SiteTemplates;

function homeSections(string $design): array
{
    $home = collect(SiteStarter::pages($design))->firstWhere('key', 'home');

    return $home['sections'];
}

it('lists Cornerstone as a church design in the picker', function () {
    $church = collect(SiteTemplates::catalogue()['templates'])->firstWhere('key', 'cornerstone');

    expect($church)->not->toBeNull()
        ->and($church['name'])->toBe('Cornerstone')
        ->and($church['category'])->toBe('Church')
        ->and(SiteStarter::has('cornerstone'))->toBeTrue()
        ->and(SiteTemplates::preview('cornerstone', 'dark')['mode'])->toBe('dark')
        ->and(SiteTemplates::preview('cornerstone')['mode'])->toBe('light');
});

it('has every kind of section Hearth has, so a church loses nothing by choosing it', function () {
    $hearth = array_unique(array_column(homeSections('hearth'), 0));
    $cornerstone = array_unique(array_column(homeSections('cornerstone'), 0));

    expect(array_diff($hearth, $cornerstone))->toBe([]);

    foreach (['books', 'albums', 'social', 'signup', 'cta', 'sermons', 'events', 'faq', 'reviews', 'ministries'] as $type) {
        expect($cornerstone)->toContain($type);
    }
});

it('starts with the tabbed welcome, stacked sermons, a beliefs carousel and events beside a photo', function () {
    $sections = homeSections('cornerstone');
    $variant = fn (string $type) => array_values(array_unique(array_column(array_filter($sections, fn ($s) => $s[0] === $type), 1)));

    expect($sections[0][0])->toBe('hero')
        ->and($sections[0][1])->toBe('tabs')
        ->and($sections[0][2]['announcement'])->not->toBe('')
        ->and($variant('sermons'))->toBe(['stack'])
        ->and($variant('events'))->toBe(['feature'])
        ->and($variant('faq'))->toContain('carousel')->toContain('list');
});

it('comes with sample sermons, events, books, stories and beliefs, not empty boxes', function () {
    $by = fn (string $type, string $variant) => collect(homeSections('cornerstone'))->first(fn ($s) => $s[0] === $type && $s[1] === $variant)[2]['items'];

    expect(count($by('sermons', 'stack')))->toBeGreaterThanOrEqual(4)
        ->and(count($by('events', 'feature')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('books', 'shelf')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('reviews', 'quote')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('faq', 'carousel')))->toBeGreaterThanOrEqual(5)
        ->and($by('sermons', 'stack')[0]['title'])->not->toBe('')
        ->and($by('events', 'feature')[0]['name'])->not->toBe('');
});

it('keeps all seven pages and each page has sections', function () {
    $pages = SiteStarter::pages('cornerstone');

    expect(array_column($pages, 'key'))->toBe(['home', 'about', 'messages', 'groups', 'events', 'give', 'visit']);

    foreach ($pages as $page) {
        expect($page['sections'])->not->toBeEmpty();
    }
});
