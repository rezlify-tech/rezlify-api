<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Support\ImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop([
        'name' => 'Tunde Fashion', 'description' => 'Clothes.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '3 Market Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->owner = $shop->user->fresh();
    Sanctum::actingAs($this->owner);

    $this->site = $shop->site()->create(['template_key' => 'fresh', 'mode' => 'light', 'title' => 'Tunde Fashion', 'name' => 'tundefashion']);
    $home = $this->site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home']);
    $home->sections()->create(['type' => 'hero', 'variant' => 'a', 'content' => []]);
    $this->site->publish();
});

function addShirt($test): array
{
    return $test->postJson('/api/me/site/products', [
        'name' => 'Ankara shirt', 'price_naira' => 15000, 'compare_at_price_naira' => 20000, 'unit' => 'piece',
        'options' => [
            ['name' => 'Size', 'kind' => 'size', 'values' => [['label' => 'M'], ['label' => 'L']]],
            ['name' => 'Colour', 'kind' => 'colour', 'values' => [['label' => 'Black', 'swatch' => '#1B1B1B'], ['label' => 'Red', 'swatch' => '#C0392B']]],
        ],
    ])->assertCreated()->json('data');
}

it('adds a product with sizes and colours and makes every combination', function () {
    $product = addShirt($this);

    expect($product['price'])->toBe(1500000)
        ->and($product['price_naira'])->toBe(15000)
        ->and($product['compare_at_price'])->toBe(2000000)
        ->and($product['slug'])->toBe('ankara-shirt')
        ->and($product['options'])->toHaveCount(2)
        ->and($product['options'][1]['values'][0]['swatch'])->toBe('#1B1B1B')
        ->and($product['variants'])->toHaveCount(4);

    $this->postJson('/api/me/site/products', ['name' => 'Ankara shirt', 'price_naira' => 100])->assertCreated()->assertJsonPath('data.slug', 'ankara-shirt-2');
});

it('keeps "order" for the customer\'s order lookup page', function () {
    $this->postJson('/api/me/site/products', ['name' => 'Order', 'price_naira' => 100])->assertCreated()->assertJsonPath('data.slug', 'order-2');
});

it('checks what the owner sends', function () {
    $this->postJson('/api/me/site/products', ['name' => 'X', 'price_naira' => 0])->assertJsonValidationErrors('price_naira');
    $this->postJson('/api/me/site/products', ['name' => 'X', 'price_naira' => 500, 'compare_at_price_naira' => 400])->assertJsonValidationErrors('compare_at_price_naira');
    $this->postJson('/api/me/site/products', ['name' => 'X', 'price_naira' => 500, 'unit' => 'furlong'])->assertJsonValidationErrors('unit');
    $this->postJson('/api/me/site/products', ['name' => 'X', 'price_naira' => 500, 'options' => [['name' => 'Colour', 'kind' => 'colour', 'values' => [['label' => 'Red', 'swatch' => 'red']]]]])
        ->assertJsonValidationErrors('options.0.values.0.swatch');

    $many = array_map(fn ($i) => ['label' => "V$i"], range(1, 12));
    $this->postJson('/api/me/site/products', ['name' => 'X', 'price_naira' => 500, 'options' => [
        ['name' => 'A', 'kind' => 'text', 'values' => $many], ['name' => 'B', 'kind' => 'text', 'values' => $many],
    ]])->assertJsonValidationErrors('options');
});

it('sets the unit’s least and step when none is given, and keeps a variant’s own price and stock', function () {
    $rice = $this->postJson('/api/me/site/products', ['name' => 'Rice', 'price_naira' => 2500, 'unit' => 'kg', 'stock' => 20])->assertCreated()->json('data');
    expect($rice['min_quantity'])->toBe(0.5)->and($rice['quantity_step'])->toBe(0.5);

    $shirt = addShirt($this);
    $variant = $shirt['variants'][0]['id'];
    $this->patchJson("/api/me/site/products/{$shirt['id']}/variants/$variant", ['price_naira' => 18000, 'stock' => 5, 'sku' => 'AK-M-BLK'])
        ->assertOk()->assertJsonPath('data.variants.0.own_price', 1800000)->assertJsonPath('data.variants.0.stock', 5)->assertJsonPath('data.variants.0.sku', 'AK-M-BLK');
    $this->patchJson("/api/me/site/products/{$shirt['id']}/variants/$variant", ['price_naira' => null])->assertJsonPath('data.variants.0.price', 1500000);
});

it('uploads and removes product photos', function () {
    Storage::fake(ImageStore::disk());
    $product = addShirt($this);

    $this->post("/api/me/site/products/{$product['id']}/photos", ['photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonCount(2, 'data.photos');

    $paths = collect($this->getJson('/api/me/site/products')->json('data.0.photos'))->pluck('path');
    $this->patchJson("/api/me/site/products/{$product['id']}/photos", ['keep' => [$paths[1], 'sites/other/hack.jpg']])
        ->assertOk()->assertJsonCount(1, 'data.photos')->assertJsonPath('data.photos.0.path', $paths[1]);
    Storage::disk(ImageStore::disk())->assertMissing($paths[0]);
});

it('shows visitors only what is visible, with no stock figures', function () {
    $product = addShirt($this);
    $this->patchJson("/api/me/site/products/{$product['id']}/variants/{$product['variants'][0]['id']}", ['stock' => 9, 'is_visible' => false]);
    $this->postJson('/api/me/site/products', ['name' => 'Secret', 'price_naira' => 1000, 'is_visible' => false])->assertCreated();

    $list = $this->getJson('/api/sites/tundefashion/products')->assertOk()->json('data');

    expect($list)->toHaveCount(1)
        ->and($list[0]['variants'])->toHaveCount(3)
        ->and($list[0]['variants'][0])->not->toHaveKey('stock')
        ->and($list[0])->not->toHaveKey('track_stock');
    $this->getJson('/api/sites/tundefashion/products/ankara-shirt')->assertOk()->assertJsonPath('data.name', 'Ankara shirt');
    $this->getJson('/api/sites/tundefashion/products/secret')->assertNotFound();
    $this->getJson('/api/sites/nothere/products')->assertNotFound();
});

it('keeps the shop window shut until the site is published', function () {
    $this->site->forceFill(['published' => null])->save();
    $this->getJson('/api/sites/tundefashion/products')->assertNotFound();
});

it('lets a visitor fill a basket without an account, with live prices', function () {
    $shirt = addShirt($this);
    $variantId = $shirt['variants'][0]['id'];
    $this->patchJson("/api/me/site/products/{$shirt['id']}/variants/$variantId", ['stock' => 3, 'price_naira' => 18000]);
    $rice = $this->postJson('/api/me/site/products', ['name' => 'Rice', 'price_naira' => 2500, 'unit' => 'kg', 'stock' => 20])->json('data');

    $first = $this->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $shirt['id'], 'variant_id' => $variantId, 'quantity' => 2])->assertCreated();
    $token = $first->json('token');
    $headers = ['X-Basket-Token' => $token];

    $this->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $rice['id'], 'quantity' => 2.5], $headers)
        ->assertCreated()->assertJsonPath('data.count', 2)->assertJsonPath('data.subtotal', 3600000 + 625000);

    $lineId = $first->json('data.lines.0.id');
    $this->patchJson("/api/sites/tundefashion/basket/items/$lineId", ['quantity' => 4], $headers)->assertJsonValidationErrors('quantity');
    $this->patchJson("/api/sites/tundefashion/basket/items/$lineId", ['quantity' => 1], $headers)->assertOk()->assertJsonPath('data.subtotal', 1800000 + 625000);
    $this->getJson('/api/sites/tundefashion/basket', $headers)->assertOk()->assertJsonPath('data.count', 2);
    $this->deleteJson("/api/sites/tundefashion/basket/items/$lineId", [], $headers)->assertOk()->assertJsonPath('data.count', 1);
});

it('gives clear reasons when something cannot go in the basket', function () {
    $shirt = addShirt($this);
    $rice = $this->postJson('/api/me/site/products', ['name' => 'Rice', 'price_naira' => 2500, 'unit' => 'kg', 'stock' => 20])->json('data');

    $this->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $shirt['id'], 'quantity' => 1])
        ->assertJsonValidationErrors('quantity');
    $this->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $rice['id'], 'quantity' => 0.25])->assertJsonValidationErrors('quantity');
    $this->postJson('/api/sites/tundefashion/basket/items', ['product_id' => 9999, 'quantity' => 1])->assertJsonValidationErrors('product_id');
    $this->getJson('/api/sites/tundefashion/basket')->assertOk()->assertJsonPath('data.count', 0);
    $this->patchJson('/api/sites/tundefashion/basket/items/1', ['quantity' => 1], ['X-Basket-Token' => 'wrong'])->assertNotFound();
});

it('keeps one owner away from another owner’s products', function () {
    $product = addShirt($this);

    $state = State::first();
    $other = new Shop([
        'name' => 'Other', 'description' => 'x', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Road',
    ]);
    $other->user_id = User::factory()->create()->id;
    $other->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $other->site()->create(['template_key' => 'fresh', 'mode' => 'light', 'title' => 'Other', 'name' => 'othershop']);
    Sanctum::actingAs($other->user->fresh());

    $this->patchJson("/api/me/site/products/{$product['id']}", ['name' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/me/site/products/{$product['id']}")->assertNotFound();
    expect($this->getJson('/api/me/site/products')->json('data'))->toBe([]);
});

it('reorders and removes products', function () {
    $a = addShirt($this);
    $b = $this->postJson('/api/me/site/products', ['name' => 'Rice', 'price_naira' => 2500])->json('data');

    $this->postJson('/api/me/site/products/order', ['ids' => [$b['id']]])->assertJsonValidationErrors('ids');
    $this->postJson('/api/me/site/products/order', ['ids' => [$b['id'], $a['id']]])->assertOk()->assertJsonPath('data.0.name', 'Rice');
    $this->deleteJson("/api/me/site/products/{$a['id']}")->assertOk();
    expect($this->getJson('/api/me/site/products')->json('data'))->toHaveCount(1);
});

it('tells the owner how many products the shop has', function () {
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.product_count', 0);

    addShirt($this);
    $this->postJson('/api/me/site/products', ['name' => 'Cap', 'price_naira' => 3000])->assertCreated();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.product_count', 2);
});
