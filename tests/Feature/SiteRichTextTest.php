<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SectionRich;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function richSection(): array
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'rt'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $section = $page->sections()->create(['type' => 'mission', 'variant' => 'statement', 'content' => ['title' => 'Come as you are'], 'position' => 0]);
    Sanctum::actingAs($user);

    return [$site, $section];
}

it('keeps only known looks and drops anything else', function () {
    $clean = SectionRich::clean(['title' => 'Hello', 'rich' => [
        'title' => [
            ['t' => 'Hel', 'c' => '#DC2626', 's' => 'xl', 'w' => 800, 'f' => 'playfair', 'i' => true, 'u' => true, 'style' => 'x', 'onclick' => 'y'],
            ['t' => 'lo', 'c' => 'url(javascript:alert(1))', 's' => 'giant', 'w' => 999, 'f' => 'comic'],
            ['t' => ''],
            ['nope' => 1],
        ],
        'bad key!' => [['t' => 'x', 'w' => 700]],
        'plain' => [['t' => 'No look at all']],
    ]]);

    expect($clean['rich'])->toHaveKey('title')->not->toHaveKey('bad key!')->not->toHaveKey('plain');
    expect($clean['rich']['title'])->toBe([
        ['t' => 'Hel', 'c' => '#dc2626', 's' => 'xl', 'w' => 800, 'f' => 'playfair', 'i' => true, 'u' => true],
        ['t' => 'lo'],
    ]);
});

it('removes the whole note when nothing has a look', function () {
    expect(SectionRich::clean(['title' => 'x', 'rich' => ['title' => [['t' => 'x']]]]))->toBe(['title' => 'x']);
    expect(SectionRich::clean(['title' => 'x', 'rich' => 'junk']))->toBe(['title' => 'x']);
    expect(SectionRich::clean(['title' => 'x']))->toBe(['title' => 'x']);
});

it('cleans formatted words when a section is saved, and hands them back', function () {
    [, $section] = richSection();

    $this->patchJson('/api/me/site/sections/'.$section->id, ['content' => [
        'title' => 'Come as you are',
        'rich' => ['title' => [['t' => 'Come as ', 'c' => '#111111'], ['t' => 'you', 'w' => 800, 'class' => 'evil'], ['t' => ' are']]],
    ]])->assertOk();

    $saved = $section->fresh()->content;
    expect($saved['title'])->toBe('Come as you are');
    expect($saved['rich']['title'][1])->toBe(['t' => 'you', 'w' => 800]);

    $shown = collect($this->getJson('/api/me/site')->assertOk()->json('data.pages.0.sections'))->first();
    expect($shown['content']['rich']['title'][0]['c'])->toBe('#111111');
});

it('keeps the section size limit when formatting is added', function () {
    [, $section] = richSection();
    $runs = array_fill(0, 500, ['t' => str_repeat('a', 2000), 'w' => 700]);

    // Cleaning keeps at most 60 runs of 2000 letters, which is still too much for one section.
    $this->patchJson('/api/me/site/sections/'.$section->id, ['content' => ['title' => 'x', 'rich' => ['title' => $runs]]])->assertUnprocessable();

    // A sensible amount of formatting is fine, and only the first 60 pieces are ever kept.
    $few = array_fill(0, 100, ['t' => 'ab', 'w' => 700]);
    $this->patchJson('/api/me/site/sections/'.$section->id, ['content' => ['title' => 'x', 'rich' => ['title' => $few]]])->assertOk();
    expect(count($section->fresh()->content['rich']['title']))->toBe(60);
});

it('keeps the looks of words inside list items and cleans them the same way', function () {
    $clean = SectionRich::clean(['title' => 'Events', 'items' => [
        ['name' => 'Revival', 'rich' => ['name' => [['t' => 'Rev', 'c' => '#DC2626', 'x' => 'evil'], ['t' => 'ival']], 'other' => [['t' => 'plain']]]],
        ['name' => 'Plain night'],
        'not an item',
    ]]);

    expect($clean['items'][0]['rich'])->toBe(['name' => [['t' => 'Rev', 'c' => '#dc2626'], ['t' => 'ival']]]);
    expect($clean['items'][1])->toBe(['name' => 'Plain night']);
    expect($clean['items'][2])->toBe('not an item');
});

it('saves formatted words inside a list item', function () {
    [, $section] = richSection();

    $this->patchJson('/api/me/site/sections/'.$section->id, ['content' => [
        'items' => [['name' => 'Revival night', 'rich' => ['name' => [['t' => 'Revival', 'w' => 800], ['t' => ' night']]]]],
    ]])->assertOk();

    expect($section->fresh()->content['items'][0]['rich']['name'][0])->toBe(['t' => 'Revival', 'w' => 800]);
});
