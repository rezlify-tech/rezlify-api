<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteStarter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('starts each home page in the order that suits the business', function (string $design, array $types) {
    expect(array_map(fn ($section) => $section[0], SiteStarter::pages($design)[0]['sections']))->toBe($types);
})->with([
    'home' => ['home', ['hero', 'stats', 'categories', 'products', 'promos', 'sale', 'reviews', 'logos', 'steps', 'faq', 'contact', 'cta']],
    'tech' => ['tech', ['hero', 'stats', 'categories', 'sale', 'products', 'promos', 'logos', 'reviews', 'steps', 'faq', 'contact', 'cta']],
    'mall' => ['mall', ['hero', 'stats', 'categories', 'sale', 'products', 'promos', 'logos', 'reviews', 'steps', 'faq', 'contact', 'cta']],
    'fashion' => ['fashion', ['hero', 'stats', 'categories', 'sale', 'products', 'promos', 'logos', 'reviews', 'steps', 'faq', 'contact', 'cta']],
    'hush' => ['hush', ['hero', 'stats', 'categories', 'products', 'steps', 'reviews', 'faq', 'contact', 'cta']],
    'swift' => ['swift', ['hero', 'stats', 'products', 'steps', 'reviews', 'faq', 'contact', 'cta']],
    'bakery' => ['bakery', ['hero', 'stats', 'categories', 'products', 'steps', 'reviews', 'faq', 'contact', 'cta']],
    'market' => ['market', ['hero', 'stats', 'categories', 'products', 'steps', 'reviews', 'faq', 'contact', 'cta']],
    'glow' => ['glow', ['hero', 'stats', 'categories', 'products', 'steps', 'reviews', 'faq', 'contact', 'cta']],
    'feast' => ['feast', ['hero', 'stats', 'menu', 'about', 'gallery', 'steps', 'reviews', 'booking', 'contact', 'cta']],
    'muse' => ['muse', ['hero', 'stats', 'pricing', 'gallery', 'about', 'reviews', 'steps', 'faq', 'contact', 'cta']],
    'salon' => ['salon', ['hero', 'stats', 'pricing', 'gallery', 'team', 'about', 'reviews', 'booking', 'faq', 'contact']],
]);

it('fills in a part once when the home page and another page share it', function () {
    $site = new Site(['template_key' => 'tech', 'mode' => 'light', 'title' => 'Ada Gadgets']);
    $site->user_id = User::factory()->create()->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    foreach (['contact', 'steps'] as $type) {
        $copies = $site->sections()->where('type', $type)->get();
        expect($copies)->toHaveCount(2)
            ->and($copies->pluck('link_key')->filter()->unique())->toHaveCount(1)
            ->and($copies->pluck('link_key')->filter())->toHaveCount(2);
    }
});
