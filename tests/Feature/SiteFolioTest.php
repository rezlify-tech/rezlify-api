<?php

use App\Support\SiteStarter;
use App\Support\SiteTemplates;

function foPages(): array
{
    return SiteStarter::pages('folio');
}

function foHome(): array
{
    return collect(foPages())->firstWhere('key', 'home')['sections'];
}

it('lists Folio as an authors design in the picker, in light and dark', function () {
    $folio = collect(SiteTemplates::catalogue()['templates'])->firstWhere('key', 'folio');

    expect($folio)->not->toBeNull()
        ->and($folio['name'])->toBe('Folio')
        ->and($folio['category'])->toBe('Authors')
        ->and(SiteStarter::has('folio'))->toBeTrue()
        ->and(SiteTemplates::preview('folio', 'dark')['mode'])->toBe('dark')
        ->and(SiteTemplates::preview('folio')['mode'])->toBe('light');
});

it('opens with the book first, then the facts, the shelf, what is inside and the readers', function () {
    $types = array_column(foHome(), 0);

    expect(foHome()[0][0])->toBe('hero')
        ->and(foHome()[0][1])->toBe('book')
        ->and(array_slice($types, 0, 5))->toBe(['hero', 'services', 'books', 'steps', 'reviews'])
        ->and($types)->toContain('about')->toContain('faq')->toContain('signup')->toContain('cta')->toContain('social');
});

it('comes with sample books, chapters and reviews, not empty boxes', function () {
    $by = fn (string $type) => collect(foHome())->first(fn ($s) => $s[0] === $type)[2]['items'];

    expect(count($by('books')))->toBeGreaterThanOrEqual(3)
        ->and($by('books')[0]['title'])->not->toBe('')
        ->and($by('books')[0]['price'])->not->toBe('')
        ->and(count($by('steps')))->toBeGreaterThanOrEqual(6)
        ->and(count($by('reviews')))->toBeGreaterThanOrEqual(3)
        ->and(count($by('services')))->toBe(4);
});

it('has four pages with sections, and a contact form', function () {
    $pages = foPages();

    expect(array_column($pages, 'key'))->toBe(['home', 'books', 'about', 'contact']);
    foreach ($pages as $page) {
        expect($page['sections'])->not->toBeEmpty();
    }
    $contact = collect($pages)->firstWhere('key', 'contact')['sections'][0];
    expect($contact[0])->toBe('contact')->and($contact[1])->toBe('form');
});

it('uses only kinds of section the church designs already draw', function () {
    $hearth = array_unique(array_column(collect(SiteStarter::pages('beacon'))->firstWhere('key', 'home')['sections'], 0));
    $known = array_merge($hearth, ['services', 'steps']);

    foreach (foPages() as $page) {
        foreach ($page['sections'] as $section) {
            expect($known)->toContain($section[0]);
        }
    }
});

it('says nothing about church, sermons or pastors', function () {
    $all = strtolower(json_encode(foPages()));

    foreach (['church', 'sermon', 'pastor', 'sunday', 'prayer request'] as $word) {
        expect($all)->not->toContain($word);
    }
});
