<?php

use App\Support\SiteStarter;
use App\Support\SiteTemplates;

function fmHome(string $key): array
{
    return collect(SiteStarter::pages($key))->firstWhere('key', 'home')['sections'];
}

it('offers four author designs in the picker', function () {
    $authors = collect(SiteTemplates::catalogue()['templates'])->where('category', 'Authors')->pluck('key')->sort()->values()->all();

    expect($authors)->toBe(['folio', 'opus', 'quire', 'vellum']);
    foreach ($authors as $key) {
        expect(SiteStarter::has($key))->toBeTrue()->and(SiteTemplates::preview($key, 'dark')['mode'])->toBe('dark');
    }
});

it('opens each design with its own hero layout', function () {
    expect(fmHome('folio')[0][1])->toBe('book')
        ->and(fmHome('quire')[0][1])->toBe('shelf')
        ->and(fmHome('opus')[0][1])->toBe('launch')
        ->and(fmHome('vellum')[0][1])->toBe('editorial');
});

it('lets the hero be the shelf on Quire, and keeps a second list of books on Opus', function () {
    expect(array_column(fmHome('quire'), 0))->not->toContain('books')
        ->and(array_column(fmHome('opus'), 0))->toContain('books')
        ->and(array_column(SiteStarter::pages('quire'), 'key'))->toContain('books');
    $booksPage = collect(SiteStarter::pages('quire'))->firstWhere('key', 'books')['sections'];
    expect(array_column($booksPage, 0))->toContain('books');
});

it('gives every design a home, books, about and contact page, with a signup', function () {
    foreach (['folio', 'quire', 'opus', 'vellum'] as $key) {
        $pages = SiteStarter::pages($key);
        expect(array_column($pages, 'key'))->toBe(['home', 'books', 'about', 'contact'])
            ->and(array_column(fmHome($key), 0))->toContain('signup');
    }
});

it('says nothing about church in any author design', function () {
    foreach (['quire', 'opus', 'vellum'] as $key) {
        $all = strtolower(json_encode(SiteStarter::pages($key)));
        foreach (['church', 'sermon', 'pastor', 'sunday'] as $word) {
            expect($all)->not->toContain($word);
        }
    }
});
