<?php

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
    $this->getJson('/api/site-templates')
        ->assertOk()
        ->assertJsonPath('data.categories', ['Church', 'Store', 'Services', 'Restaurant', 'Beauty & Fashion'])
        ->assertJsonPath('data.templates.0.key', 'anchor')
        ->assertJsonPath('data.templates.0.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.0.pages')
        ->assertJsonPath('data.templates.0.pages.0.key', 'home')
        ->assertJsonPath('data.templates.1.key', 'market')
        ->assertJsonPath('data.templates.1.category', 'Store')
        ->assertJsonPath('data.templates.1.mode', 'light')
        ->assertJsonCount(7, 'data.templates.1.pages')
        ->assertJsonPath('data.templates.2.key', 'studio')
        ->assertJsonPath('data.templates.2.category', 'Services')
        ->assertJsonCount(7, 'data.templates.2.pages')
        ->assertJsonPath('data.templates.3.key', 'feast')
        ->assertJsonPath('data.templates.3.category', 'Restaurant')
        ->assertJsonPath('data.templates.3.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.3.pages')
        ->assertJsonPath('data.templates.4.key', 'muse')
        ->assertJsonPath('data.templates.4.category', 'Beauty & Fashion')
        ->assertJsonCount(7, 'data.templates.4.pages')
        ->assertJsonPath('data.templates.5.key', 'grace')
        ->assertJsonPath('data.templates.5.category', 'Church')
        ->assertJsonPath('data.templates.5.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.5.pages')
        ->assertJsonPath('data.templates.6.key', 'shiloh')
        ->assertJsonPath('data.templates.6.category', 'Church')
        ->assertJsonPath('data.templates.6.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.6.pages')
        ->assertJsonPath('data.templates.7.key', 'volt')
        ->assertJsonPath('data.templates.7.category', 'Services')
        ->assertJsonPath('data.templates.7.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.7.pages')
        ->assertJsonPath('data.templates.8.key', 'haven')
        ->assertJsonPath('data.templates.8.category', 'Church')
        ->assertJsonPath('data.templates.8.mode', 'light')
        ->assertJsonCount(7, 'data.templates.8.pages')
        ->assertJsonPath('data.templates.9.key', 'aura')
        ->assertJsonPath('data.templates.9.category', 'Services')
        ->assertJsonPath('data.templates.9.mode', 'dark')
        ->assertJsonCount(7, 'data.templates.9.pages')
        ->assertJsonPath('data.templates.10.key', 'lens')
        ->assertJsonPath('data.templates.10.category', 'Services')
        ->assertJsonPath('data.templates.10.mode', 'light')
        ->assertJsonCount(7, 'data.templates.10.pages');
});

it('starts a Grace church website with its seven pages and a hero followed by the service times', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Grace Church', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'grace', 'title' => 'Grace Church'])->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    expect(collect($site['pages'][0]['sections'])->pluck('type')->take(3)->all())->toBe(['hero', 'services', 'about'])
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'about', 'messages', 'groups', 'events', 'give', 'visit']);
});

it('starts a Shiloh church website with its seven pages and a live hero followed by the weekly programs', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Shiloh Church', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'shiloh', 'title' => 'Shiloh Church'])->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    expect(collect($site['pages'][0]['sections'])->pluck('type')->take(3)->all())->toBe(['hero', 'services', 'faq'])
        ->and($site['pages'][0]['sections'][0]['variant'])->toBe('live')
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'about', 'programs', 'messages', 'give', 'connect', 'visit']);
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

it('starts a Haven church website with Grace\'s seven pages and Haven\'s own welcome words', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Haven Chapel', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'haven', 'title' => 'Haven Chapel'])->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    expect(collect($site['pages'][0]['sections'])->pluck('type')->take(3)->all())->toBe(['hero', 'services', 'about'])
        ->and($site['pages'][0]['sections'][0]['content']['headlineEnd'])->toBe('worship.')
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'about', 'messages', 'groups', 'events', 'give', 'visit']);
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

it('starts a Lens photographer website with its seven pages, a viewfinder hero, a photo grid, packages and open dates', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Lens Studio', 'description' => 'Photography.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Studio Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'lens', 'title' => 'Lens Studio'])->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');
    $home = collect($site['pages'][0]['sections']);

    expect($home->pluck('type')->take(4)->all())->toBe(['hero', 'about', 'gallery', 'pricing'])
        ->and($home[0]['variant'])->toBe('reel')
        ->and($home[2]['content']['items'])->toHaveCount(8)
        ->and(collect($site['pages'][2]['sections'])->firstWhere('type', 'pricing')['content']['items'])->toHaveCount(3)
        ->and($home->firstWhere('type', 'pricing')['variant'])->toBe('list')
        ->and($home->firstWhere('type', 'pricing')['content']['items'])->toHaveCount(4)
        ->and($home->firstWhere('type', 'booking')['content']['items'])->toHaveCount(4)
        ->and(collect($site['pages'][1]['sections'])->pluck('variant')->all())->toBe(['work', 'strip'])
        ->and(collect($site['pages'])->pluck('key')->all())->toBe(['home', 'portfolio', 'packages', 'about', 'reviews', 'book', 'contact']);
});

it('shows a design filled with its starter words, in the mode asked for', function () {
    $light = $this->getJson('/api/site-templates/anchor/preview?mode=light')->assertOk()->json('data');

    expect($light['template_key'])->toBe('anchor')->and($light['mode'])->toBe('light')
        ->and($light['title'])->toBe('Grace Chapel')
        ->and($light['pages'])->toHaveCount(7)
        ->and($light['pages'][0]['slug'])->toBe('')
        ->and($light['pages'][0]['sections'][0])->toHaveKeys(['id', 'type', 'variant', 'content', 'settings']);

    $this->getJson('/api/site-templates/feast/preview?mode=dark')->assertOk()->assertJsonCount(7, 'data.pages');
    $this->getJson('/api/site-templates/anchor/preview')->assertOk()->assertJsonPath('data.mode', 'dark');
    $this->getJson('/api/site-templates/zion/preview')->assertNotFound();
    $this->getJson('/api/site-templates/anchor/preview?mode=pink')->assertStatus(422);
});

it('only starts a website from a design we have', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Grace Chapel', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $this->postJson('/api/me/site', ['template_key' => 'zion', 'title' => 'Grace Chapel'])->assertJsonValidationErrors('template_key');
    $this->postJson('/api/me/site', ['template_key' => 'anchor', 'title' => 'Grace Chapel'])->assertCreated()->assertJsonCount(7, 'data.pages');
});

it('starts a store website with its seven pages, and its shop page holds the products', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Bola Fresh', 'description' => 'Groceries.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'market', 'mode' => 'light', 'title' => 'Bola Fresh', 'name' => 'bolafresh'])
        ->assertCreated()->assertJsonCount(7, 'data.pages')->json('data');

    $pages = collect($site['pages'])->keyBy('slug');
    expect($pages->keys()->all())->toBe(['', 'shop', 'about', 'delivery', 'reviews', 'gallery', 'contact'])
        ->and($pages['shop']['sections'][0]['type'])->toBe('products')
        ->and($pages['']['sections'][0]['variant'])->toBe('split');

    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/sites/bolafresh')->assertOk()->assertJsonPath('data.template_key', 'market');
});

it('previews the store design too', function () {
    $this->getJson('/api/site-templates/market/preview')->assertOk()->assertJsonPath('data.mode', 'light')->assertJsonPath('data.title', 'Bola Fresh Market');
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
    foreach (['market', 'studio', 'feast', 'muse'] as $key) {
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
