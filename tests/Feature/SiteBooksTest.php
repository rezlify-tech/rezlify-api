<?php

use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('knows the sermon books section', function () {
    expect(SiteSectionTypes::TYPES)->toContain('books');
});

it('gives Hearth sample books on its home and messages pages that the owner can replace', function () {
    $pages = collect(SiteStarter::pages('hearth'))->keyBy('key');

    foreach (['home', 'messages'] as $key) {
        $books = collect($pages[$key]['sections'])->first(fn ($section) => $section[0] === 'books');
        expect($books)->not->toBeNull()
            ->and($books[1])->toBe('shelf')
            ->and($books[2]['items'])->toHaveCount(4)
            ->and($books[2]['items'][0])->toHaveKeys(['title', 'series', 'price', 'readUrl', 'pdfUrl', 'buyUrl']);
    }
});

it('starts a Hearth website with its books, and lets the owner add one', function () {
    Sanctum::actingAs(User::factory()->create());
    $site = $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Hearth Church'])->assertCreated()->json('data');

    $section = collect($site['pages'][0]['sections'])->firstWhere('type', 'books');
    expect($section)->not->toBeNull();

    $items = $section['content']['items'];
    $items[] = ['title' => 'My new book', 'series' => '', 'text' => '', 'photo' => '', 'price' => 'Free', 'pages' => '', 'readUrl' => '', 'pdfUrl' => 'https://example.com/book.pdf', 'buyUrl' => ''];

    $this->patchJson("/api/me/site/sections/{$section['id']}", ['content' => ['items' => $items] + $section['content'], 'variant' => 'list'])
        ->assertOk()
        ->assertJsonPath('data.pages.0.sections.'.collect($site['pages'][0]['sections'])->search(fn ($s) => $s['id'] === $section['id']).'.variant', 'list');
});
