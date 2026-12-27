<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function shopOwner(string $name = 'Grace Chapel'): User
{
    $state = State::first();
    $shop = new Shop([
        'name' => $name, 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    return $shop->user->fresh();
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $this->owner = shopOwner();
    Sanctum::actingAs($this->owner);
});

function startSite($test, string $name = 'gracechapel'): array
{
    return $test->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'Grace Chapel', 'name' => $name])
        ->assertCreated()->json('data');
}

it('needs a website to be started first, and starts one with a home page', function () {
    $this->getJson('/api/me/site')->assertNotFound();

    $site = startSite($this);

    expect($site['pages'])->toHaveCount(1)
        ->and($site['pages'][0]['key'])->toBe('home')
        ->and($site['pages'][0]['sections'])->toBe([])
        ->and($site['mode'])->toBe('dark');
    // A business may have more than one website (the limit is tested in SiteMultipleTest).
    $this->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'Again'])->assertCreated();
});

it('keeps addresses unique and away from our own names', function () {
    startSite($this);
    Sanctum::actingAs(shopOwner('Other Church'));

    $this->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'Other', 'name' => 'gracechapel'])->assertJsonValidationErrors('name');
    $this->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'Other', 'name' => 'admin'])->assertJsonValidationErrors('name');
    $this->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'Other', 'name' => 'Bad Name!'])->assertJsonValidationErrors('name');
});

it('changes colours, mode and contact details', function () {
    startSite($this);

    $this->patchJson('/api/me/site', [
        'mode' => 'light',
        'colors' => ['accent' => '#3F5B34'],
        'contact' => ['phone' => '08141314105', 'email' => ''],
    ])->assertOk()->assertJsonPath('data.mode', 'light')->assertJsonPath('data.colors.accent', '#3F5B34')
        ->assertJsonPath('data.contact.phone', '08141314105')->assertJsonMissingPath('data.contact.email');

    $this->patchJson('/api/me/site', ['colors' => ['accent' => 'red']])->assertJsonValidationErrors('colors.accent');
    $this->patchJson('/api/me/site', ['colors' => ['sparkle' => '#FFFFFF']])->assertJsonValidationErrors('colors');
});

it('saves only the social links that are filled in, and says which one is wrong', function () {
    startSite($this);

    $this->putJson('/api/me/site/social', ['links' => ['facebook' => 'gracechapel', 'instagram' => '', 'whatsapp' => '08141314105']])
        ->assertOk()->assertJsonCount(2, 'data.social')->assertJsonPath('data.social.1.url', 'https://wa.me/2348141314105');

    $this->putJson('/api/me/site/social', ['links' => ['website' => 'javascript:alert(1)']])->assertJsonValidationErrors('links.website');
    $this->putJson('/api/me/site/social', ['links' => ['myspace' => 'x']])->assertJsonValidationErrors('links');
});

it('adds, orders, hides and removes pages, but the home page stays', function () {
    $site = startSite($this);
    $home = $site['pages'][0]['id'];

    $about = $this->postJson('/api/me/site/pages', ['title' => 'About us'])->assertCreated()->json('created');
    $this->postJson('/api/me/site/pages', ['title' => 'About us'])->assertCreated();

    $pages = $this->getJson('/api/me/site')->json('data.pages');
    expect(collect($pages)->pluck('slug')->all())->toBe(['', 'about-us', 'about-us-2']);

    $this->postJson('/api/me/site/pages/order', ['ids' => [$about, $home]])->assertJsonValidationErrors('ids');
    $ids = collect($pages)->pluck('id')->reverse()->values()->all();
    $this->postJson('/api/me/site/pages/order', ['ids' => $ids])->assertOk();
    expect($this->getJson('/api/me/site')->json('data.pages.2.key'))->toBe('home');

    $this->patchJson("/api/me/site/pages/$home", ['is_visible' => false])->assertJsonValidationErrors('is_visible');
    $this->patchJson("/api/me/site/pages/$about", ['is_visible' => false, 'slug' => 'who-we-are'])->assertOk();
    $this->patchJson("/api/me/site/pages/$about", ['slug' => ''])->assertJsonValidationErrors('slug');
    $this->deleteJson("/api/me/site/pages/$home")->assertStatus(422);
    $this->deleteJson("/api/me/site/pages/$about")->assertOk();
});

it('adds a section, swaps its look, hides it and switches off a moving part', function () {
    $site = startSite($this);
    $home = $site['pages'][0]['id'];

    $this->postJson("/api/me/site/pages/$home/sections", [
        'type' => 'hero', 'variant' => 'photo-pill', 'content' => ['headline' => 'Welcome home.'], 'settings' => ['marquee' => true, 'animations' => true],
    ])->assertCreated();
    $id = $this->getJson('/api/me/site')->json('data.pages.0.sections.0.id');

    $this->patchJson("/api/me/site/sections/$id", ['variant' => 'overlay', 'settings' => ['marquee' => false]])
        ->assertOk()
        ->assertJsonPath('data.pages.0.sections.0.variant', 'overlay')
        ->assertJsonPath('data.pages.0.sections.0.content.headline', 'Welcome home.')
        ->assertJsonPath('data.pages.0.sections.0.settings.marquee', false)
        ->assertJsonPath('data.pages.0.sections.0.settings.animations', true);

    $this->patchJson("/api/me/site/sections/$id", ['is_visible' => false])->assertJsonPath('data.pages.0.sections.0.is_visible', false);

    $this->postJson("/api/me/site/pages/$home/sections", ['type' => 'nonsense', 'variant' => 'a'])->assertJsonValidationErrors('type');
    $this->patchJson("/api/me/site/sections/$id", ['settings' => ['marquee' => ['x']]])->assertJsonValidationErrors('settings');
    $this->deleteJson("/api/me/site/sections/$id")->assertOk()->assertJsonCount(0, 'data.pages.0.sections');
});

it('orders sections', function () {
    $site = startSite($this);
    $home = $site['pages'][0]['id'];
    foreach (['hero', 'about', 'faq'] as $type) {
        $this->postJson("/api/me/site/pages/$home/sections", ['type' => $type, 'variant' => 'a'])->assertCreated();
    }
    $ids = collect($this->getJson('/api/me/site')->json('data.pages.0.sections'))->pluck('id')->reverse()->values()->all();

    $this->postJson("/api/me/site/pages/$home/sections/order", ['ids' => $ids])->assertOk();

    expect(collect($this->getJson('/api/me/site')->json('data.pages.0.sections'))->pluck('type')->all())->toBe(['faq', 'about', 'hero']);
});

it('keeps one owner out of another owner’s website', function () {
    $site = startSite($this);
    $home = $site['pages'][0]['id'];
    $this->postJson("/api/me/site/pages/$home/sections", ['type' => 'hero', 'variant' => 'a'])->assertCreated();
    $sectionId = $this->getJson('/api/me/site')->json('data.pages.0.sections.0.id');

    Sanctum::actingAs(shopOwner('Other Church'));
    $this->patchJson("/api/me/site/sections/$sectionId", ['is_visible' => false])->assertNotFound();
    $this->patchJson("/api/me/site/pages/$home", ['title' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/me/site/sections/$sectionId")->assertNotFound();
});

it('publishes only when ready, shows the public the published version, and tracks later edits', function () {
    $site = startSite($this);
    $home = $site['pages'][0]['id'];

    $this->postJson('/api/me/site/publish')->assertStatus(422);
    $this->getJson('/api/sites/gracechapel')->assertNotFound();

    $this->postJson("/api/me/site/pages/$home/sections", ['type' => 'hero', 'variant' => 'a', 'content' => ['headline' => 'Welcome home.']])->assertCreated();
    $this->postJson('/api/me/site/publish')->assertOk()->assertJsonPath('data.has_unpublished_changes', false);

    $this->getJson('/api/sites/gracechapel')->assertOk()
        ->assertJsonPath('data.name', 'gracechapel')
        ->assertJsonPath('data.pages.0.sections.0.content.headline', 'Welcome home.');

    $sectionId = $this->getJson('/api/me/site')->json('data.pages.0.sections.0.id');
    $this->patchJson("/api/me/site/sections/$sectionId", ['content' => ['headline' => 'New words']])
        ->assertJsonPath('data.has_unpublished_changes', true);

    $this->getJson('/api/sites/gracechapel')->assertJsonPath('data.pages.0.sections.0.content.headline', 'Welcome home.');

    Site::first()->forceFill(['suspended_at' => now()])->save();
    $this->getJson('/api/sites/gracechapel')->assertNotFound();
});

it('needs the owner to choose an address before publishing', function () {
    // "My website" is not a business name, so no address can be made from it.
    $site = $this->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'My website'])->assertCreated()->json('data');
    $this->postJson('/api/me/site/pages/'.$site['pages'][0]['id'].'/sections', ['type' => 'hero', 'variant' => 'a'])->assertCreated();

    $this->postJson('/api/me/site/publish')->assertStatus(422)->assertJsonPath('message', 'Choose your website address first.');
});

it('starts a Hearth website with seven pages of sections to edit', function () {
    $site = $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Grace Chapel', 'name' => 'gracechapel'])->assertCreated()->json('data');

    expect(collect($site['pages'])->pluck('slug')->all())->toBe(['', 'about', 'messages', 'get-involved', 'events', 'give', 'visit'])
        ->and(collect($site['pages'][0]['sections'])->pluck('type')->all())->toBe(['hero', 'steps', 'about', 'sermons', 'books', 'events', 'ministries', 'team', 'albums', 'give', 'booking', 'reviews', 'faq', 'cta', 'signup', 'contact'])
        ->and($site['pages'][0]['sections'][0]['variant'])->toBe('tilted')
        ->and($site['pages'][0]['sections'][0]['content']['headlineStart'])->toBe('Come as you are.')
        ->and($site['pages'][0]['sections'][0]['settings']['animations'])->toBeTrue();

    // Every starter section is a kind the builder knows, and it can be published as it is.
    foreach ($site['pages'] as $page) {
        foreach ($page['sections'] as $section) {
            expect($section['type'])->toBeIn(\App\Support\SiteSectionTypes::TYPES);
        }
    }
    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/sites/gracechapel')->assertOk()->assertJsonCount(7, 'data.pages');
});

it('keeps starter words and styles apart, so swapping a hero never loses what was typed', function () {
    $site = $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Grace Chapel'])->json('data');
    $hero = $site['pages'][0]['sections'][0];

    $this->patchJson("/api/me/site/sections/{$hero['id']}", ['content' => $hero['content'] + [], 'variant' => 'photo-overlay'])
        ->assertOk()
        ->assertJsonPath('data.pages.0.sections.0.variant', 'photo-overlay')
        ->assertJsonPath('data.pages.0.sections.0.content.headlineStart', 'Come as you are.');
});

it('saves a photo for a section and gives back its address', function () {
    \Illuminate\Support\Facades\Storage::fake('public');
    $home = startSite($this)['pages'][0]['id'];

    $url = $this->postJson('/api/me/site/photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->image('front.jpg', 900, 600)])
        ->assertCreated()->json('data.url');

    expect($url)->toBeString()->toContain('/sites/');

    // The address lives in a section's content like any other word.
    $this->postJson("/api/me/site/pages/$home/sections", ['type' => 'hero', 'variant' => 'photo-pill', 'content' => ['photo' => $url]])->assertCreated();
    $this->getJson('/api/me/site')->assertJsonPath('data.pages.0.sections.0.content.photo', $url);
});

it('turns away a file that is not a picture, and a visitor without a website', function () {
    \Illuminate\Support\Facades\Storage::fake('public');
    startSite($this);

    $this->postJson('/api/me/site/photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf')])->assertUnprocessable();
    $this->postJson('/api/me/site/photos', [])->assertUnprocessable();

    Sanctum::actingAs(shopOwner('Other Chapel'));
    $this->postJson('/api/me/site/photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->image('a.jpg')])->assertNotFound();
});
