<?php

use App\Support\SiteStarter;
use App\Support\SiteTemplates;

function slfHome(): array
{
    return collect(SiteStarter::pages('shelf'))->firstWhere('key', 'home')['sections'];
}

it('offers Shelf as the one author design', function () {
    $authors = collect(SiteTemplates::catalogue()['templates'])->where('category', 'Authors')->pluck('key')->all();

    expect($authors)->toBe(['shelf'])
        ->and(SiteStarter::has('shelf'))->toBeTrue()
        ->and(SiteTemplates::preview('shelf', 'dark')['mode'])->toBe('dark');
});

it('has a home, books, about and contact page', function () {
    expect(array_column(SiteStarter::pages('shelf'), 'key'))->toBe(['home', 'books', 'about', 'contact']);
});

it('opens with the stacked covers and a trust strip, then the books', function () {
    $home = slfHome();

    expect($home[0][0])->toBe('hero')->and($home[0][1])->toBe('stack')
        ->and($home[1][0])->toBe('services')->and($home[1][1])->toBe('trust')
        ->and($home[2][0])->toBe('books')->and($home[2][1])->toBe('grid')
        ->and($home[3][0])->toBe('books')->and($home[3][1])->toBe('showcase')
        ->and(array_column($home, 0))->toContain('reviews', 'signup', 'faq', 'about');
});

it('keeps one list of books: the find-your-next-book block carries none of its own', function () {
    $showcase = slfHome()[3];

    expect($showcase[2])->not->toHaveKey('items')
        ->and(count(slfHome()[2][2]['items']))->toBe(4);
});

it('tells readers about the free sample and says nothing about church', function () {
    $all = strtolower(json_encode(SiteStarter::pages('shelf')));

    expect($all)->toContain('free sample');
    foreach (['church', 'sermon', 'pastor', 'sunday'] as $word) {
        expect($all)->not->toContain($word);
    }
});
