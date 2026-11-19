<?php

use App\Models\Listing;
use App\Models\Order;
use App\Models\User;
use App\Support\ReceiptCode;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false, 'rezlify.web_url' => 'https://rezlify.com']);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first(); // Tunde Gadgets, Akure
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create(['name' => 'Ngozi Eze']);
});

/** The buyer places an order for the iPhone. Pays for it unless told not to. Returns the order id. */
function receiptOrder(bool $pay = true): string
{
    Sanctum::actingAs(test()->buyer);
    $id = test()->postJson('/api/orders', ['listing_id' => test()->iphone->id, 'delivery_method' => 'meetup'])->assertCreated()->json('data.id');
    if ($pay) {
        test()->postJson("/api/orders/{$id}/simulate-payment")->assertJsonPath('data.status', 'paid');
    }

    return $id;
}

it('has no receipt until the order is paid', function () {
    $id = receiptOrder(pay: false);

    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.actions.receipt', false);
    $this->getJson("/api/orders/{$id}/receipt")->assertNotFound();
});

it('gives the buyer and the seller a receipt, with the fee on the seller copy only', function () {
    $id = receiptOrder();
    $reference = Order::find($id)->reference;

    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.actions.receipt', true);
    $this->getJson("/api/orders/{$id}/receipt")
        ->assertOk()
        ->assertJsonPath('data.viewer', 'buyer')
        ->assertJsonPath('data.reference', $reference)
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.item.title', $this->iphone->title)
        ->assertJsonPath('data.seller.name', 'Tunde Gadgets')
        ->assertJsonPath('data.seller.place', 'Akure, Ondo')
        ->assertJsonPath('data.buyer.name', 'Ngozi Eze')
        ->assertJsonPath('data.delivery', 'Met in person')
        ->assertJsonPath('data.paid', 685000)
        ->assertJsonPath('data.fee', null)
        ->assertJsonPath('data.sellerAmount', null)
        ->assertJsonPath('data.verifyUrl', fn ($url) => str_starts_with($url, "https://rezlify.com/verify/{$reference}-"));

    Sanctum::actingAs($this->seller);
    $this->getJson("/api/orders/{$id}/receipt")
        ->assertJsonPath('data.viewer', 'seller')
        ->assertJsonPath('data.fee', 3000)
        ->assertJsonPath('data.sellerAmount', 682000);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/orders/{$id}/receipt")->assertNotFound();
});

it('lets anyone check an order receipt by its code, without private details', function () {
    $id = receiptOrder();
    $code = $this->getJson("/api/orders/{$id}/receipt")->json('data.verifyCode');

    app('auth')->forgetGuards();
    $this->getJson("/api/receipts/{$code}")
        ->assertOk()
        ->assertJsonPath('data.kind', 'order')
        ->assertJsonPath('data.reference', Order::find($id)->reference)
        ->assertJsonPath('data.item', $this->iphone->title)
        ->assertJsonPath('data.seller.name', 'Tunde Gadgets')
        ->assertJsonPath('data.buyer', 'Ngozi E.')
        ->assertJsonPath('data.paid', 685000)
        ->assertJsonPath('data.refunded', null)
        ->assertJsonMissingPath('data.fee');
});

it('shows a refund on the check', function () {
    $id = receiptOrder();
    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/refund")->assertOk();

    $this->getJson('/api/receipts/'.ReceiptCode::forOrder(Order::find($id)))
        ->assertOk()
        ->assertJsonPath('data.status', 'refunded')
        ->assertJsonPath('data.refunded', 685000);
});

it('does not mix up order and booking codes', function () {
    $order = Order::find(receiptOrder());
    $code = ReceiptCode::forOrder($order);
    $sig = substr($code, strrpos($code, '-') + 1);
    $short = substr($order->reference, strpos($order->reference, '-') + 1);

    // The same signature on a booking-style reference fails.
    $this->getJson("/api/receipts/RZK-{$short}-{$sig}")->assertNotFound();
    $this->getJson('/api/receipts/'.substr($code, 0, -1).(str_ends_with($code, 'A') ? 'B' : 'A'))->assertNotFound();
});

it('does not verify an unpaid order', function () {
    $order = Order::find(receiptOrder(pay: false));

    $this->getJson('/api/receipts/'.ReceiptCode::forOrder($order))->assertNotFound();
});
