<?php

use App\Enums\ListingStatus;
use App\Enums\ShopStatus;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\State;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->owner = Listing::where('title', 'like', 'iPhone 13%')->first()->user;
    $state = State::where('slug', 'ondo')->first();

    $this->shop = new Shop([
        'name' => 'Ade Gadgets',
        'description' => 'Phones, laptops and accessories. Original products with warranty.',
        'categories' => ['phones-tablets'],
        'state_id' => $state->id,
        'address' => '12 Oba Adesida Road',
        'landmark' => 'Opposite the bank',
        'latitude' => 7.255235,
        'longitude' => 5.216691,
        'opening_hours' => 'Mon – Sat, 8am – 7pm',
        'cac_number' => 'BN 1234567',
    ]);
    $this->shop->user_id = $this->owner->id;
    $this->shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'cac_verified_at' => now()])->save();
    Listing::where('user_id', $this->owner->id)->update(['shop_id' => $this->shop->id]);
});

it('shows an approved business page with its live ads', function () {
    $live = Listing::where('shop_id', $this->shop->id)->where('status', ListingStatus::Active)->count();

    $res = $this->getJson('/api/shops/ade-gadgets')
        ->assertOk()
        ->assertJsonPath('shop.name', 'Ade Gadgets')
        ->assertJsonPath('shop.isCacVerified', true)
        ->assertJsonPath('shop.landmark', 'Opposite the bank')
        ->assertJsonPath('shop.activeListings', $live)
        ->assertJsonPath('shop.owner.id', $this->owner->id)
        ->assertJsonMissingPath('shop.cacNumber')
        ->assertJsonMissingPath('shop.owner.email');

    expect($res->json('data'))->toHaveCount($live)
        ->and($res->json('data.0.shop.slug'))->toBe('ade-gadgets');
});

it('puts the business name on ads only while the business is approved', function () {
    $ad = Listing::where('shop_id', $this->shop->id)->where('status', ListingStatus::Active)->first();

    $this->getJson("/api/listings/{$ad->id}")
        ->assertJsonPath('data.shop.name', 'Ade Gadgets')
        ->assertJsonPath('data.seller.shopSlug', 'ade-gadgets');

    $this->shop->forceFill(['status' => ShopStatus::Suspended])->save();

    $this->getJson("/api/listings/{$ad->id}")
        ->assertJsonPath('data.shop', null)
        ->assertJsonPath('data.seller.shopSlug', null);
    $this->getJson('/api/shops/ade-gadgets')->assertNotFound();
});

it('has no page for a business that is still waiting', function () {
    $this->shop->forceFill(['status' => ShopStatus::Pending])->save();
    $this->getJson('/api/shops/ade-gadgets')->assertNotFound();
    $this->getJson('/api/shops/nobody-here')->assertNotFound();
});

it('keeps website paths free when naming a shop', function () {
    $shop = new Shop(['name' => 'Open']);
    $shop->user_id = \App\Models\User::factory()->create()->id;
    $shop->save();
    expect($shop->slug)->toBe('open-shop');
});

it('lists approved businesses in the sitemap', function () {
    $this->getJson('/api/sitemap')->assertOk()->assertJsonPath('shops.0.slug', 'ade-gadgets');
});

it('tells the website where the owner\'s profile is', function () {
    \Laravel\Sanctum\Sanctum::actingAs($this->owner);
    $this->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('data.business.slug', 'ade-gadgets')
        ->assertJsonPath('data.business.status', 'active');

    $this->getJson('/api/shops/ade-gadgets')->assertOk()->assertJsonPath('isOwner', true);
});

it('still opens a lapsed business page for its owner, with its ads', function () {
    \App\Models\Setting::set('business_subscriptions', 'on');
    \App\Models\Setting::set('business_grace_days', 7);
    $this->shop->forceFill(['subscription_ends_at' => now()->subDays(30)])->save();

    $this->getJson('/api/shops/ade-gadgets')->assertNotFound();

    \Laravel\Sanctum\Sanctum::actingAs($this->owner);
    $res = $this->getJson('/api/shops/ade-gadgets')->assertOk()
        ->assertJsonPath('ownerNotice.adsHidden', true);
    expect($res->json('data'))->not->toBeEmpty();
});
