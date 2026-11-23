<?php

use App\Enums\ListingStatus;
use App\Models\LedgerEntry;
use App\Models\Listing;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false, 'rezlify.payments.expires_minutes' => 30]);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    // Tunde (verified, can take payments) sells both.
    $this->phone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->laptop = Listing::where('title', 'like', 'MacBook Air%')->first();
    $this->laptop->forceFill(['quantity' => 3])->save();
    $this->cartSeller = $this->phone->user;
    $this->shopper = User::factory()->create();
});

function cartOf(array $pairs): array
{
    return array_map(fn ($p) => ['listing_id' => $p[0]->id, 'quantity' => $p[1]], $pairs);
}

function paidCart(): string
{
    Sanctum::actingAs(test()->shopper);
    $id = test()->postJson('/api/orders/cart', ['items' => cartOf([[test()->phone, 1], [test()->laptop, 2]]), 'delivery_method' => 'seller_delivery'])
        ->assertCreated()->json('data.id');
    test()->postJson("/api/orders/{$id}/simulate-payment")->assertJsonPath('data.status', 'paid');

    return $id;
}

it('prices a cart with today\'s prices and trims quantities to what\'s left', function () {
    $res = $this->postJson('/api/cart/quote', ['items' => cartOf([[$this->phone, 3], [$this->laptop, 2], [$this->laptop, 1]])])->assertOk();

    expect($res->json('items'))->toHaveCount(2)
        ->and($res->json('items.0.quantity'))->toBe(1)
        ->and($res->json('items.0.trimmed'))->toBeTrue()
        ->and($res->json('items.1.quantity'))->toBe(3)
        ->and($res->json('total'))->toBe($this->phone->price + 3 * $this->laptop->price)
        ->and($res->json('deliveryOptions'))->toBe(['meetup', 'seller_delivery'])
        ->and($res->json('canCheckout'))->toBeTrue()
        ->and($res->json('store.sellerId'))->toBe($this->cartSeller->id);

    // Another seller's product in the same cart.
    $other = Listing::where('status', ListingStatus::Active)->where('user_id', '!=', $this->cartSeller->id)->first();
    $mixed = $this->postJson('/api/cart/quote', ['items' => cartOf([[$this->phone, 1], [$other, 1]])])->assertOk();
    expect($mixed->json('canCheckout'))->toBeFalse()
        ->and($mixed->json('problems.0'))->toContain('one store');
});

it('places one order for the whole cart, reserves every product, and puts them back if cancelled', function () {
    Sanctum::actingAs($this->shopper);
    $res = $this->postJson('/api/orders/cart', ['items' => cartOf([[$this->phone, 1], [$this->laptop, 2]]), 'delivery_method' => 'seller_delivery', 'delivery_note' => 'Allen Avenue'])
        ->assertCreated()
        ->assertJsonPath('data.itemCount', 2)
        ->assertJsonPath('data.quantity', 3)
        ->assertJsonPath('data.items.1.quantity', 2)
        ->assertJsonPath('data.itemAmount', $this->phone->price + 2 * $this->laptop->price)
        ->assertJsonPath('data.payment.amount', $this->phone->price + 2 * $this->laptop->price);

    expect($this->phone->fresh()->quantity)->toBe(0)
        ->and($this->laptop->fresh()->quantity)->toBe(1);

    // Same cart again: the same order.
    expect($this->postJson('/api/orders/cart', ['items' => cartOf([[$this->laptop, 2], [$this->phone, 1]]), 'delivery_method' => 'seller_delivery'])->json('data.id'))
        ->toBe($res->json('data.id'));

    // A changed cart from the same store replaces the unpaid one.
    $next = $this->postJson('/api/orders/cart', ['items' => cartOf([[$this->phone, 1], [$this->laptop, 3]]), 'delivery_method' => 'seller_delivery'])->assertCreated();
    expect($next->json('data.id'))->not->toBe($res->json('data.id'))
        ->and(Order::find($res->json('data.id'))->status->value)->toBe('cancelled')
        ->and($this->laptop->fresh()->quantity)->toBe(0);

    $this->postJson("/api/orders/{$next->json('data.id')}/cancel")->assertOk();
    expect($this->phone->fresh()->quantity)->toBe(1)
        ->and($this->laptop->fresh()->quantity)->toBe(3);
});

it('refuses carts it can\'t fill', function () {
    Sanctum::actingAs($this->shopper);
    $other = Listing::where('status', ListingStatus::Active)->where('user_id', '!=', $this->cartSeller->id)->first();
    $this->postJson('/api/orders/cart', ['items' => cartOf([[$this->phone, 1], [$other, 1]]), 'delivery_method' => 'meetup'])->assertStatus(422);
    $this->postJson('/api/orders/cart', ['items' => cartOf([[$this->phone, 2], [$this->laptop, 1]]), 'delivery_method' => 'meetup'])->assertStatus(409);
    $this->postJson('/api/orders/cart', ['items' => [], 'delivery_method' => 'meetup'])->assertJsonValidationErrors('items');

    Sanctum::actingAs($this->cartSeller);
    $this->postJson('/api/orders/cart', ['items' => cartOf([[$this->phone, 1], [$this->laptop, 1]]), 'delivery_method' => 'meetup'])->assertStatus(422);

    // Nothing was reserved by the failed tries.
    expect($this->phone->fresh()->quantity)->toBe(1)->and($this->laptop->fresh()->quantity)->toBe(3);
});

it('takes one payment into escrow, marks sold-out products sold, and pays the seller once on one confirmation', function () {
    $id = paidCart();
    $total = $this->phone->price + 2 * $this->laptop->price;

    expect($this->phone->fresh()->status)->toBe(ListingStatus::Sold)
        ->and($this->laptop->fresh()->status)->toBe(ListingStatus::Active)
        ->and($this->laptop->fresh()->quantity)->toBe(1)
        ->and(LedgerEntry::balance('escrow'))->toBe($total);

    Sanctum::actingAs($this->cartSeller);
    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.items.0.title', $this->phone->title)->assertJsonPath('data.role', 'selling');
    $this->postJson("/api/orders/{$id}/handed-over")->assertOk();

    Sanctum::actingAs($this->shopper);
    $this->postJson("/api/orders/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'released');
    expect(LedgerEntry::balance('escrow'))->toBe(0);
});

it('puts every product back on sale when a paid cart is refunded', function () {
    $id = paidCart();

    Sanctum::actingAs($this->cartSeller);
    $this->postJson("/api/orders/{$id}/refund")->assertOk()->assertJsonPath('data.status', 'refunded');

    expect($this->phone->fresh()->status)->toBe(ListingStatus::Active)
        ->and($this->phone->fresh()->quantity)->toBe(1)
        ->and($this->laptop->fresh()->quantity)->toBe(3);
});

it('turns a one-product cart into an ordinary Buy now order', function () {
    Sanctum::actingAs($this->shopper);
    $this->postJson('/api/orders/cart', ['items' => cartOf([[$this->laptop, 2]]), 'delivery_method' => 'meetup'])
        ->assertCreated()
        ->assertJsonPath('data.itemCount', 1)
        ->assertJsonPath('data.items', null)
        ->assertJsonPath('data.quantity', 2);
});
