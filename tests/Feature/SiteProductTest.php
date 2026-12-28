<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Support\SiteUnits;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop([
        'name' => 'Tunde Fashion',
        'description' => 'Clothes and shoes.',
        'kind' => 'shop',
        'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'),
        'address' => '3 Market Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    $this->site = $shop->site()->create(['template_key' => 'fresh', 'mode' => 'light', 'title' => 'Tunde Fashion']);
    $this->product = $this->site->products()->create([
        'name' => 'Ankara shirt', 'slug' => 'ankara-shirt', 'price' => 1500000, 'unit' => 'piece',
    ]);
});

it('makes a variant for every size and colour', function () {
    $this->product->addOption('Size', 'size', ['S', 'M', 'L']);
    $this->product->addOption('Colour', 'colour', ['Black' => '#1B1B1B', 'Red' => '#C0392B']);

    expect($this->product->variants()->count())->toBe(6)
        ->and($this->product->options()->count())->toBe(2)
        ->and($this->product->options()->where('kind', 'colour')->first()->values()->first()->swatch)->toBe('#1B1B1B');
});

it('finds a variant by the picked values in any order and keeps its own price and stock', function () {
    $size = $this->product->addOption('Size', 'size', ['M', 'L']);
    $colour = $this->product->addOption('Colour', 'colour', ['Black' => '#1B1B1B']);
    $medium = $size->values()->first();
    $black = $colour->values()->first();

    $variant = $this->product->variantFor([$black->id, $medium->id]);
    $variant->update(['price' => 1800000, 'stock' => 4]);

    expect($variant->label())->toBe('M / Black')
        ->and($this->product->unitPrice($variant))->toBe(1800000)
        ->and($this->product->unitPrice())->toBe(1500000)
        ->and($this->product->availableStock($variant))->toBe(4.0);

    // A new option changes every combination, so variants are rebuilt from the new set.
    $this->product->addOption('Fit', 'text', ['Slim']);
    expect($this->product->variants()->count())->toBe(2);
});

it('keeps stock on the variant, and rejects more than is in stock', function () {
    $size = $this->product->addOption('Size', 'size', ['M']);
    $variant = $this->product->variantFor([$size->values()->first()->id]);
    $variant->update(['stock' => 2]);

    expect($this->product->acceptsQuantity(2, $variant))->toBeTrue()
        ->and($this->product->acceptsQuantity(3, $variant))->toBeFalse();
});

it('sells by weight in steps, and never half a shoe', function () {
    $rice = $this->site->products()->create(['name' => 'Rice', 'slug' => 'rice', 'price' => 250000, 'unit' => 'kg', 'stock' => 50]);
    $rice->applyUnitDefaults();
    $rice->save();

    expect($rice->acceptsQuantity(0.5))->toBeTrue()
        ->and($rice->acceptsQuantity(2.5))->toBeTrue()
        ->and($rice->acceptsQuantity(0.25))->toBeFalse()
        ->and($rice->acceptsQuantity(2.3))->toBeFalse()
        ->and($this->product->acceptsQuantity(1.5))->toBeFalse()
        ->and(SiteUnits::label('kg', 2.5))->toBe('2.5 kg')
        ->and(SiteUnits::label('plate', 1))->toBe('1 plate')
        ->and(SiteUnits::label('plate', 3))->toBe('3 plates');
});

it('leaves stock alone when the owner does not track it', function () {
    $this->product->update(['track_stock' => false]);

    expect($this->product->availableStock())->toBeNull()
        ->and($this->product->acceptsQuantity(500))->toBeTrue();
});

it('keeps products when their website goes, and removes options and variants with the product', function () {
    $this->product->addOption('Size', 'size', ['S', 'M']);
    $this->site->delete();

    expect($this->product->fresh()->sites()->count())->toBe(0);
    $this->product->fresh()->delete();
    expect(\App\Models\SiteProduct::count())->toBe(0)
        ->and(\App\Models\SiteProductVariant::count())->toBe(0)
        ->and(\App\Models\SiteProductOptionValue::count())->toBe(0);
});
