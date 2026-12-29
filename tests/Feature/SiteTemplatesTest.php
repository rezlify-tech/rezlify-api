<?php
// tpl-shift-done: design positions in this file already account for the removed store designs.

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('lists only the finished designs, with their kinds and pages', function () {
    $response = $this->getJson('/api/site-templates')
        ->assertOk()
        ->assertJsonPath('data.categories.0', 'Church')
        ->assertJsonPath('data.templates.0.key', 'hearth')
        ->assertJsonPath('data.templates.0.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.0.pages')
        ->assertJsonPath('data.templates.0.pages.0.key', 'home');

    $keys = collect($response->json('data.templates'))->pluck('key');
    expect($keys)->toContain('orbit')->toContain('feast')->toContain('muse')
        ->not->toContain('studio')->not->toContain('volt')->not->toContain('aura')->toContain('lens')
        ->not->toContain('anchor')->not->toContain('grace')->not->toContain('shiloh')->not->toContain('haven');
});



it('starts a Volt services website with its seven pages, a glowing hero then the sliding words', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Volt Repairs', 'description' => 'Repairs.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Main Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'volt', 'title' => 'Volt Repairs'])->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    expect(collect($site['pages'][0]['sections'])->pluck('type')->take(3)->all())->toBe(['hero', 'text', 'pricing'])
        ->and($site['pages'][0]['sections'][0]['variant'])->toBe('glow')
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'services', 'work', 'about', 'reviews', 'quote', 'contact']);
});


it('starts an Aura services website with its seven pages and a hero with its problem picker', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Aura Cooling', 'description' => 'Repairs.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Main Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'aura', 'title' => 'Aura Cooling'])->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    expect(collect($site['pages'][0]['sections'])->pluck('type')->take(3)->all())->toBe(['hero', 'pricing', 'about'])
        ->and($site['pages'][0]['sections'][0]['variant'])->toBe('aurora')
        ->and($site['pages'][0]['sections'][0]['content']['items'])->toHaveCount(4)
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'services', 'work', 'about', 'reviews', 'quote', 'contact']);
});

it('starts a Lens photographer website with its six pages, a viewfinder opening, a booking calendar and client albums', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Lens Studio', 'description' => 'Photography.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Studio Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'lens', 'title' => 'Lens Studio'])->assertCreated()->assertJsonCount(6, 'data.pages')->json('data');
    $home = collect($site['pages'][0]['sections']);
    expect($home->pluck('type')->all())->toBe(['hero', 'gallery', 'beforeafter', 'about', 'pricing', 'booking', 'albums', 'steps']);
    expect($home[0]['variant'])->toBe('reel')
        ->and($home[0]['content']['font'])->toBe('jakarta')
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'portfolio', 'packages', 'about', 'book', 'albums'])
        ->and(collect($site['pages'][4]['sections'])->first()['variant'])->toBe('calendar')
        ->and(collect($site['pages'][5]['sections'])->first()['type'])->toBe('albums');
});

it('starts a Haven house agent website with its five pages, homes with their fees, and a viewing picker', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Femi Homes', 'description' => 'House agent.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'dwell', 'title' => 'Femi Homes'])->assertCreated()->assertJsonCount(5, 'data.pages')->json('data');
    $home = collect($site['pages'][0]['sections']);

    expect($home->pluck('type')->all())->toBe(['hero', 'listings', 'listings', 'booking', 'services', 'about', 'cta'])
        ->and($home->pluck('variant')->all())->toBe(['finder', 'homes', 'movein', 'viewing', 'areas', 'agent', 'landlord'])
        ->and($home[1]['content']['items'][0])->toHaveKeys(['price', 'agency', 'agreement', 'caution', 'service'])
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'homes', 'book', 'landlords', 'about'])
        ->and($site['pages'][1]['sections'][0]['content'])->toBe($home[1]['content']);
});

it('shows a design filled with its starter words, in the mode asked for', function () {
    $light = $this->getJson('/api/site-templates/hearth/preview?mode=light')->assertOk()->json('data');

    expect($light['template_key'])->toBe('hearth')->and($light['mode'])->toBe('light')
        ->and($light['title'])->toBe('Hearth Church')
        ->and($light['pages'])->toHaveCount(7)
        ->and($light['pages'][0]['slug'])->toBe('')
        ->and($light['pages'][0]['sections'][0])->toHaveKeys(['id', 'type', 'variant', 'content', 'settings']);

    $this->getJson('/api/site-templates/feast/preview?mode=dark')->assertOk()->assertJsonCount(7, 'data.pages');
    $this->getJson('/api/site-templates/hearth/preview')->assertOk()->assertJsonPath('data.mode', 'dark');
    $this->getJson('/api/site-templates/zion/preview')->assertNotFound();
    $this->getJson('/api/site-templates/hearth/preview?mode=pink')->assertStatus(422);
});

it('only starts a website from a design we have', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Grace Chapel', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $this->postJson('/api/me/site', ['template_key' => 'zion', 'title' => 'Grace Chapel'])->assertJsonValidationErrors('template_key');
    $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'Grace Chapel'])->assertCreated()->assertJsonCount(7, 'data.pages');
});



it('starts a services website with a booking form on its home and book pages', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Glow Studio', 'description' => 'Salon.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'studio', 'mode' => 'light', 'title' => 'Glow Studio', 'name' => 'glowstudio'])
        ->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    $pages = collect($site['pages'])->keyBy('slug');
    expect($pages->keys()->all())->toBe(['', 'services', 'about', 'team', 'gallery', 'reviews', 'book']);
    foreach (['', 'book'] as $slug) {
        expect(collect($pages[$slug]['sections'])->pluck('type')->all())->toContain('booking');
    }

    $this->postJson('/api/me/site/publish')->assertOk();
    $this->postJson('/api/sites/glowstudio/enquiries', ['name' => 'Ada', 'phone' => '08031234567'])->assertCreated();
});

it('starts the store and services designs with icons on their steps and numbers', function () {
    foreach (['studio', 'feast', 'muse'] as $key) {
        $sections = collect(\App\Support\SiteStarter::pages($key))->flatMap(fn ($page) => $page['sections']);
        foreach (['steps', 'stats'] as $type) {
            $items = $sections->filter(fn ($s) => $s[0] === $type)->flatMap(fn ($s) => $s[2]['items']);
            expect($items)->not->toBeEmpty();
            $items->each(fn ($item) => expect($item['icon'] ?? '')->not->toBe(''));
        }
    }
});

it('starts a restaurant website with a menu, grouped dishes, and a reservation form', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Mama Put', 'description' => 'Food.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'feast', 'mode' => 'dark', 'title' => 'Mama Put', 'name' => 'mamaput'])
        ->assertCreated()->assertJsonCount(8, 'data.pages')->json('data');

    $pages = collect($site['pages'])->keyBy('slug');
    expect($pages->keys()->all())->toBe(['', 'menu', 'about', 'gallery', 'reviews', 'reserve', 'contact', 'shop'])
        ->and($pages['shop']['is_visible'])->toBeFalse()
        ->and(collect($pages['shop']['sections'])->pluck('type')->all())->toContain('products');

    $menu = collect($pages['menu']['sections'])->firstWhere('type', 'menu');
    expect($menu['content']['orderLabel'])->toBe('Order');
    expect(collect($menu['content']['items'])->pluck('group')->unique()->values()->all())->toBe(['Starters', 'Mains', 'Drinks', 'Desserts'])
        ->and(collect($pages['reserve']['sections'])->pluck('type')->all())->toContain('booking');

    // The shop page stays out of sight until the owner shows it.
    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/sites/mamaput')->assertOk()->assertJsonCount(7, 'data.pages');
});

it('starts a beauty and fashion website with a lookbook and a booking form', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Amara Styles', 'description' => 'Salon.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'muse', 'mode' => 'light', 'title' => 'Amara Styles', 'name' => 'amarastyles'])
        ->assertCreated()->assertJsonCount(8, 'data.pages')->json('data');

    $pages = collect($site['pages'])->keyBy('slug');
    expect($pages->keys()->all())->toBe(['', 'services', 'lookbook', 'about', 'team', 'reviews', 'book', 'shop'])
        ->and($pages['shop']['is_visible'])->toBeFalse()
        ->and(collect($pages['lookbook']['sections'])->firstWhere('type', 'gallery')['variant'])->toBe('lookbook')
        ->and(collect($pages['book']['sections'])->pluck('type')->all())->toContain('booking');
});
