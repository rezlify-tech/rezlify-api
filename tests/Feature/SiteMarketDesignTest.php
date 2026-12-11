<?php

use App\Models\Site;
use App\Models\User;
use App\Support\SiteDeliverySlots;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function mkShop(): Site
{
    config(['services.paystack.secret_key' => null]);

    $user = User::factory()->create();
    $site = new Site(['template_key' => 'market', 'mode' => 'light', 'title' => 'Green Basket', 'name' => 'mk'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Green Basket']])->save();

    return $site;
}

function mkCheckout($test, Site $site, array $extra = [])
{
    $product = $site->products()->create(['name' => 'Tomatoes', 'slug' => 'tomatoes', 'price' => 180_000, 'unit' => 'kg', 'min_quantity' => 0.5, 'quantity_step' => 0.5, 'track_stock' => false]);
    $token = $test->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $product->id, 'quantity' => 1])->assertCreated()->json('token');

    return $test->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/checkout", $extra + ['customer_name' => 'Ada', 'phone' => '08031234567', 'delivery_method' => 'delivery', 'address' => '12 Oba Adesida Road']);
}

it('lists Market under Food & drink', function () {
    expect(SiteTemplates::has('market'))->toBeTrue()
        ->and(SiteTemplates::category('market'))->toBe('Food & drink')
        ->and(SiteTemplates::startable())->toContain('market');
});

it('starts Market with a shop and only valid section types', function () {
    $pages = SiteStarter::pages('market');
    expect(array_column($pages, 'key'))->toBe(['home', 'shop', 'about', 'faq', 'contact']);

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }

    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('split');
});

it('seeds the Market pages on a new site', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'market', 'mode' => 'light', 'title' => 'Green Basket', 'name' => 'mk'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(5)
        ->and($site->pages()->where('key', 'home')->first()->sections()->where('type', 'products')->exists())->toBeTrue();
});

it('keeps the delivery time on a delivery order', function () {
    $site = mkShop();

    mkCheckout($this, $site, ['delivery_slot' => 'afternoon'])->assertCreated()
        ->assertJsonPath('data.delivery_slot', 'afternoon')
        ->assertJsonPath('data.delivery_slot_label', 'Afternoon');
});

it('drops the delivery time on a pickup order', function () {
    $site = mkShop();

    mkCheckout($this, $site, ['delivery_method' => 'pickup', 'delivery_slot' => 'evening'])->assertCreated()
        ->assertJsonPath('data.delivery_slot', null);
});

it('refuses a delivery time that is not offered', function () {
    $site = mkShop();

    mkCheckout($this, $site, ['delivery_slot' => 'midnight'])->assertUnprocessable()->assertJsonValidationErrors('delivery_slot');
});

it('names the three delivery times', function () {
    expect(SiteDeliverySlots::label('morning'))->toBe('Morning')
        ->and(SiteDeliverySlots::label('evening'))->toBe('Evening')
        ->and(SiteDeliverySlots::label(null))->toBeNull()
        ->and(SiteDeliverySlots::label('midnight'))->toBeNull();
});
