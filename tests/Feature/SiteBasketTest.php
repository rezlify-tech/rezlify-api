<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteBasket;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeSite(string $name)
{
    $state = State::first();
    $shop = new Shop([
        'name' => $name, 'description' => 'A shop.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '3 Market Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    return $shop->site()->create(['template_key' => 'fresh', 'mode' => 'light', 'title' => $name]);
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $this->site = makeSite('Tunde Fashion');
    $this->shirt = $this->site->products()->create(['name' => 'Ankara shirt', 'slug' => 'ankara-shirt', 'price' => 1500000]);
    $size = $this->shirt->addOption('Size', 'size', ['M', 'L']);
    $this->medium = $this->shirt->variantFor([$size->values()->first()->id]);
    $this->medium->update(['stock' => 3, 'price' => 1800000]);
    $this->rice = $this->site->products()->create(['name' => 'Rice', 'slug' => 'rice', 'price' => 250000, 'unit' => 'kg', 'min_quantity' => 0.5, 'quantity_step' => 0.5, 'stock' => 20]);
    $this->basket = SiteBasket::startFor($this->site);
});

it('finds a visitor’s basket by token and ignores an expired one', function () {
    expect(SiteBasket::findFor($this->site, $this->basket->token)?->id)->toBe($this->basket->id)
        ->and(SiteBasket::findFor($this->site, 'wrong'))->toBeNull()
        ->and(SiteBasket::findFor($this->site, null))->toBeNull();

    $this->basket->update(['expires_at' => now()->subMinute()]);
    expect(SiteBasket::findFor($this->site, $this->basket->token))->toBeNull();
});

it('adds the same thing twice onto one line and totals with the variant price', function () {
    $this->basket->add($this->shirt, 1, $this->medium);
    $this->basket->add($this->shirt, 1, $this->medium);
    $this->basket->add($this->rice, 2.5);

    $summary = $this->basket->summary();

    expect($summary['count'])->toBe(2)
        ->and($summary['lines'][0]['variant'])->toBe('M')
        ->and($summary['lines'][0]['quantity'])->toBe(2.0)
        ->and($summary['lines'][0]['line_total'])->toBe(3600000)
        ->and($summary['lines'][1]['quantity_label'])->toBe('2.5 kg')
        ->and($summary['lines'][1]['quantity_step'])->toEqual(0.5)
        ->and($summary['lines'][1]['line_total'])->toBe(625000)
        ->and($summary['subtotal'])->toBe(4225000);
});

it('asks for the size first, and refuses more than is in stock', function () {
    expect(fn () => $this->basket->add($this->shirt, 1))->toThrow(DomainException::class, 'choose the options');

    $this->basket->add($this->shirt, 3, $this->medium);
    expect(fn () => $this->basket->add($this->shirt, 1, $this->medium))->toThrow(DomainException::class, 'Only 3 pieces left');

    $this->medium->update(['stock' => 0]);
    $other = SiteBasket::startFor($this->site);
    expect(fn () => $other->add($this->shirt, 1, $this->medium))->toThrow(DomainException::class, 'sold out');
});

it('keeps to the unit’s least and steps', function () {
    expect(fn () => $this->basket->add($this->rice, 0.25))->toThrow(DomainException::class, 'least you can buy')
        ->and(fn () => $this->basket->add($this->rice, 1.2))->toThrow(DomainException::class, 'steps of');
});

it('changes and removes lines', function () {
    $line = $this->basket->add($this->rice, 1);
    $this->basket->setQuantity($line, 3);
    expect($this->basket->summary()['subtotal'])->toBe(750000);

    $this->basket->setQuantity($line->fresh(), 0);
    expect($this->basket->summary()['count'])->toBe(0);
});

it('leaves out products the owner has hidden', function () {
    $this->basket->add($this->rice, 1);
    $this->rice->update(['is_visible' => false]);

    expect($this->basket->summary())->toMatchArray(['count' => 0, 'subtotal' => 0]);
});

it('does not take products from another business’s site', function () {
    $otherSite = makeSite('Other Shop');
    $theirs = $otherSite->products()->create(['name' => 'Bread', 'slug' => 'bread', 'price' => 100000]);

    expect(fn () => $this->basket->add($theirs, 1))->toThrow(DomainException::class, 'not available');
});
