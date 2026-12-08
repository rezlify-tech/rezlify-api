<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteSection;
use App\Models\State;
use App\Models\User;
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
    $this->owner = $shop->user->fresh();
    Sanctum::actingAs($this->owner);

    $this->site = $this->postJson('/api/me/site', ['template_key' => 'anchor', 'mode' => 'dark', 'title' => 'Grace Chapel', 'name' => 'gracechapel'])->assertCreated()->json('data');
    $this->patchJson('/api/me/site', ['tagline' => 'A church for every family.', 'colors' => ['accent' => '#112233'], 'contact' => ['phone' => '0803 123 4567']])->assertOk();
    $this->putJson('/api/me/site/social', ['links' => ['instagram' => '@gracechapel']])->assertOk();
});

it('moves to another design: new pages and starter words, the business details stay', function () {
    $site = $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk()->json('data');

    expect($site['template_key'])->toBe('market')
        ->and(collect($site['pages'])->pluck('slug')->all())->toBe(['', 'shop', 'about', 'delivery', 'reviews', 'gallery', 'contact'])
        ->and($site['pages'][0]['sections'][0]['variant'])->toBe('split')
        ->and($site['colors'])->toBe([])                       // the new design's own colours
        ->and($site['mode'])->toBe('dark')                     // light or dark is the owner's choice
        ->and($site['title'])->toBe('Grace Chapel')
        ->and($site['name'])->toBe('gracechapel')
        ->and($site['tagline'])->toBe('A church for every family.')
        ->and($site['contact']['phone'])->toBe('0803 123 4567')
        ->and($site['social'])->toHaveCount(1)
        ->and($site['previous_template_key'])->toBe('anchor');

    expect(SiteSection::where('type', 'sermons')->count())->toBe(0); // Anchor's parts are gone from the editor
});

it('goes back to the earlier design with the owner\'s words, colours and hidden parts exactly as they were', function () {
    $hero = SiteSection::where('type', 'hero')->first();
    $hero->update(['content' => ['intro' => 'My own welcome.'] + $hero->content, 'is_visible' => false]);

    $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk();
    $back = $this->postJson('/api/me/site/template/undo')->assertOk()->json('data');

    expect($back['template_key'])->toBe('anchor')
        ->and($back['colors'])->toBe(['accent' => '#112233'])
        ->and($back['pages'])->toHaveCount(7)
        ->and($back['pages'][0]['sections'][0]['content']['intro'])->toBe('My own welcome.')
        ->and($back['pages'][0]['sections'][0]['is_visible'])->toBeFalse()
        ->and($back['previous_template_key'])->toBe('market');

    // Undo again and the store design is back, too.
    $this->postJson('/api/me/site/template/undo')->assertOk()->assertJsonPath('data.template_key', 'market');
});

it('carries what the owner wrote into the new design, and leaves starter words to the new design', function () {
    $hero = SiteSection::where('type', 'hero')->first();
    $hero->update(['content' => ['eyebrow' => 'Grace Chapel · Akure', 'intro' => 'My own welcome.'] + $hero->content, 'is_visible' => false]);

    $res = $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk();
    $site = $res->json('data');
    $newHero = $site['pages'][0]['sections'][0];

    expect($newHero['type'])->toBe('hero')
        ->and($newHero['content']['eyebrow'])->toBe('Grace Chapel · Akure')           // the owner's words came with them
        ->and($newHero['content']['intro'])->toBe('My own welcome.')
        ->and($newHero['content']['headline'])->toBe('Everything you need, delivered.') // a field Anchor does not have: the new design's own
        ->and($newHero['content']['primaryLabel'])->toBe('Shop now')                  // Anchor's starter label is not carried
        ->and($newHero['is_visible'])->toBeFalse();                                   // hiding it came too

    expect($res->json('message'))->toContain('came with you');
});

it('keeps a page the owner made, with its words', function () {
    $page = $this->postJson('/api/me/site/pages', ['title' => 'Our menu'])->assertCreated()->json('created');
    $this->postJson("/api/me/site/pages/{$page}/sections", ['type' => 'text', 'variant' => 'default', 'content' => ['text' => 'Jollof and soups.']])->assertCreated();

    $site = $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk()->json('data');
    $mine = collect($site['pages'])->firstWhere('title', 'Our menu');

    expect($mine)->not->toBeNull()
        ->and($mine['sections'][0]['content']['text'])->toBe('Jollof and soups.');
});

it('says so when a part the owner changed has no place in the new design, and brings it back on undo', function () {
    $sermon = SiteSection::where('type', 'sermons')->orderBy('id')->first();
    $sermon->update(['content' => ['title' => 'Sunday messages'] + $sermon->content]);

    $res = $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk();

    expect($res->json('message'))->toContain('1 part')
        ->and(SiteSection::where('type', 'sermons')->count())->toBe(0);

    $this->postJson('/api/me/site/template/undo')->assertOk();
    expect(SiteSection::where('type', 'sermons')->get()->map(fn ($section) => $section->content['title'])->all())->toContain('Sunday messages');
});

it('turns away a design we do not have, the one already in use, and an undo with nothing to go back to', function () {
    $this->postJson('/api/me/site/template', ['template_key' => 'grace'])->assertJsonValidationErrors('template_key');
    $this->postJson('/api/me/site/template', ['template_key' => 'blank'])->assertJsonValidationErrors('template_key');
    $this->postJson('/api/me/site/template', ['template_key' => 'anchor'])->assertStatus(422);
    $this->postJson('/api/me/site/template/undo')->assertStatus(422);
});

it('leaves the live website alone until the owner publishes', function () {
    $this->postJson('/api/me/site/publish')->assertOk();

    $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk()->assertJsonPath('data.has_unpublished_changes', true);
    $this->getJson('/api/sites/gracechapel')->assertOk()->assertJsonPath('data.template_key', 'anchor');

    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/sites/gracechapel')->assertJsonPath('data.template_key', 'market');
});

it('keeps products when the design changes', function () {
    $this->postJson('/api/me/site/products', ['name' => 'Ankara shirt', 'price_naira' => 15000])->assertCreated();

    $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertOk();

    $this->getJson('/api/me/site/products')->assertJsonCount(1, 'data');
});

it('keeps one owner away from another owner\'s website', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/site/template', ['template_key' => 'market'])->assertNotFound();
    $this->postJson('/api/me/site/template/undo')->assertNotFound();
});
