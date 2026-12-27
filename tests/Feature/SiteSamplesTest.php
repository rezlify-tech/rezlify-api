<?php

use App\Models\User;
use App\Support\SiteSamples;
use App\Support\SiteStarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** The first sample rows of one kind that a design starts with. */
function smpRows(string $design, string $type): array
{
    foreach (SiteStarter::pages($design) as $page) {
        foreach ($page['sections'] as [$kind, , $content]) {
            if ($kind === $type) {
                return $content['items'];
            }
        }
    }

    return [];
}

it('tells the website screen which made-up rows are still there', function () {
    Sanctum::actingAs(User::factory()->create());
    $site = $this->postJson('/api/me/site', ['template_key' => 'cornerstone', 'title' => 'Grace Chapel'])->assertCreated()->json('data');

    $sections = collect($site['pages'])->flatMap(fn ($page) => $page['sections']);
    expect($sections->firstWhere('type', 'sermons')['sample_rows'])->toBeGreaterThan(0)
        ->and($sections->firstWhere('type', 'reviews')['sample_rows'])->toBeGreaterThan(0)
        ->and($sections->firstWhere('type', 'hero')['sample_rows'])->toBe(0);
});

it('stops counting a row once the owner has written their own', function () {
    $rows = smpRows('cornerstone', 'reviews');
    $all = SiteSamples::count('reviews', ['items' => $rows]);
    $rows[0]['name'] = 'Kemi Ade';
    $rows[0]['text'] = 'This church took me in.';

    expect($all)->toBe(count($rows))->and(SiteSamples::count('reviews', ['items' => $rows]))->toBe($all - 1);
});

it('still counts a made-up row that was only given a photo', function () {
    $rows = smpRows('cornerstone', 'team');
    $rows[0]['photo'] = '/storage/sites/a.jpg';

    expect(SiteSamples::count('team', ['items' => $rows]))->toBe(count($rows));
});

it('leaves bracketed rows to the sample-words check, and ignores other parts', function () {
    expect(SiteSamples::count('reviews', ['items' => [['name' => '[Customer name]', 'text' => '[A short review.]']]]))->toBe(0)
        ->and(SiteSamples::count('faq', ['items' => [['q' => 'Why?', 'a' => 'Because.']]]))->toBe(0)
        ->and(SiteSamples::count('reviews', null))->toBe(0);
});
