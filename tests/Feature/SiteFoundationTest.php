<?php

use App\Enums\ShopStatus;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SiteSocialLink;
use App\Models\State;
use App\Models\City;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop([
        'name' => 'Grace Chapel',
        'description' => 'A church in Akure.',
        'kind' => 'shop',
        'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'),
        'address' => '1 Church Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    $this->site = $shop->site()->create([
        'template_key' => 'anchor',
        'mode' => 'dark',
        'title' => 'Grace Chapel',
        'contact' => ['phone' => '08141314105'],
    ]);
    $home = $this->site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $this->hero = $home->sections()->create([
        'type' => 'hero', 'variant' => 'photo-pill', 'position' => 0,
        'content' => ['headline' => 'Welcome home.'],
        'settings' => ['marquee' => true],
    ]);
    $home->sections()->create([
        'type' => 'events', 'variant' => 'cards', 'position' => 1, 'content' => ['items' => []],
    ]);
});

it('swaps a hero style without losing its words', function () {
    $this->hero->changeVariant('overlay');

    expect($this->hero->fresh()->variant)->toBe('overlay')
        ->and($this->hero->fresh()->content['headline'])->toBe('Welcome home.');
});

it('hides a section and switches off a moving part', function () {
    $this->hero->setting('marquee', false);
    $this->site->sections()->where('type', 'events')->first()->setVisible(false);

    $tree = $this->site->visibleTree();

    expect($tree[0]['sections'])->toHaveCount(1)
        ->and($tree[0]['sections'][0]['settings']['marquee'])->toBeFalse();
});

it('keeps only the social links that were filled in, as safe links', function () {
    $this->site->syncSocialLinks([
        'facebook' => 'gracechapel',
        'instagram' => '@gracechapel',
        'tiktok' => '   ',
        'whatsapp' => '08141314105',
        'youtube' => 'http://youtube.com/@gracechapel',
        'myspace' => 'gracechapel',
    ]);

    $links = $this->site->socialLinks()->pluck('url', 'platform')->all();

    expect($links)->toBe([
        'facebook' => 'https://facebook.com/gracechapel',
        'instagram' => 'https://instagram.com/gracechapel',
        'whatsapp' => 'https://wa.me/2348141314105',
        'youtube' => 'https://youtube.com/@gracechapel',
    ]);
    expect(SiteSocialLink::normalise('website', 'javascript:alert(1)'))->toBeNull();
});

it('shows the public only what was published, until the owner publishes again', function () {
    $this->site->syncSocialLinks(['facebook' => 'gracechapel']);
    $this->site->publish();

    $this->hero->update(['content' => ['headline' => 'Changed in the editor.']]);

    $published = $this->site->fresh()->published;
    expect($published['pages'][0]['sections'][0]['content']['headline'])->toBe('Welcome home.')
        ->and($published['social'][0]['platform'])->toBe('facebook');

    $this->site->fresh()->publish();
    expect($this->site->fresh()->published['pages'][0]['sections'][0]['content']['headline'])->toBe('Changed in the editor.');
});

it('removes its pages, sections and links with the site', function () {
    $this->site->syncSocialLinks(['facebook' => 'gracechapel']);
    $this->site->delete();

    expect($this->site->pages()->count())->toBe(0)
        ->and(\App\Models\SiteSection::count())->toBe(0)
        ->and(SiteSocialLink::count())->toBe(0);
});
