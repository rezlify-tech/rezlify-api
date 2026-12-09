<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SiteSection;
use App\Models\State;
use App\Models\User;
use App\Support\SiteLinks;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Grace Chapel', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $this->site = $this->postJson('/api/me/site', ['template_key' => 'grace', 'mode' => 'dark', 'title' => 'Grace Chapel', 'name' => 'gracechapel'])->assertCreated()->json('data');
});

function sectionsOf(string $type): \Illuminate\Support\Collection
{
    return SiteSection::where('type', $type)->get();
}

it('links the same part shown on several pages when a site starts', function () {
    $sermons = sectionsOf('sermons');

    expect($sermons)->toHaveCount(2)
        ->and($sermons->pluck('link_key')->unique()->all())->toBe(['sermons-photo-player']);

    $home = collect($this->site['pages'])->firstWhere('key', 'home');
    $sermonsOnHome = collect($home['sections'])->firstWhere('type', 'sermons');
    expect($sermonsOnHome['shared_with'])->toBe(['Sermons']);

    // The hero lives on one page only, so it is not linked.
    expect(sectionsOf('hero')->first()->link_key)->toBeNull();
});

it('fills a part in once and every copy shows it', function () {
    $home = sectionsOf('sermons')->first();

    $this->patchJson("/api/me/site/sections/{$home->id}", ['content' => ['title' => 'Sunday messages'] + $home->content])->assertOk();

    expect(sectionsOf('sermons')->pluck('content.title')->unique()->all())->toBe(['Sunday messages']);
});

it('keeps a copy different after "make this one different"', function () {
    [$one, $two] = [sectionsOf('faq')->first(), sectionsOf('faq')->last()];

    $res = $this->postJson("/api/me/site/sections/{$two->id}/unlink")->assertOk()->json('data');
    $this->patchJson("/api/me/site/sections/{$two->id}", ['content' => ['title' => 'Only here'] + $two->content])->assertOk();

    expect($two->fresh()->link_key)->toBeNull()
        ->and($two->fresh()->content['title'])->toBe('Only here')
        ->and($one->fresh()->content['title'])->toBe('New here?');
});

it('stops following the others when its look is changed', function () {
    $section = sectionsOf('events')->first();

    $this->patchJson("/api/me/site/sections/{$section->id}", ['variant' => 'cards'])->assertOk();

    expect($section->fresh()->link_key)->toBeNull()
        ->and(sectionsOf('events')->whereNotNull('link_key'))->toHaveCount(1);
});

it('keeps the links when the design is switched, and leaves separate copies separate', function () {
    $a = sectionsOf('faq')->first();
    $b = sectionsOf('faq')->last();
    $this->postJson("/api/me/site/sections/{$b->id}/unlink")->assertOk();
    $this->patchJson("/api/me/site/sections/{$b->id}", ['content' => ['title' => 'Only here'] + $b->content])->assertOk();
    $this->patchJson("/api/me/site/sections/{$a->id}", ['content' => ['title' => 'Everywhere else'] + $a->content])->assertOk();

    $this->postJson('/api/me/site/template', ['template_key' => 'shiloh'])->assertOk();
    $this->postJson('/api/me/site/template/undo')->assertOk();

    // Going back restores exactly what was there, links included.
    $faq = sectionsOf('faq');
    expect($faq->pluck('content.title')->unique()->sort()->values()->all())->toBe(['Everywhere else', 'Only here'])
        ->and($faq->pluck('link_key')->filter()->count())->toBe(2); // the one kept separate is still separate
    expect(sectionsOf('sermons')->pluck('link_key')->unique()->all())->toBe(['sermons-photo-player']);
});

it('links sites made before linking existed, keeping the most recently edited words', function () {
    $site = Site::first();
    SiteSection::query()->update(['link_key' => null]);
    [$old, $new] = [sectionsOf('sermons')->first(), sectionsOf('sermons')->last()];
    $old->forceFill(['content' => ['title' => 'Old words'] + $old->content, 'updated_at' => now()->subDay()])->saveQuietly();
    $new->forceFill(['content' => ['title' => 'Newest words'] + $new->content, 'updated_at' => now()])->saveQuietly();

    SiteLinks::relink($site, merge: true);

    expect(sectionsOf('sermons')->pluck('content.title')->unique()->all())->toBe(['Newest words'])
        ->and(sectionsOf('sermons')->pluck('link_key')->unique()->all())->toBe(['sermons-photo-player']);
});
