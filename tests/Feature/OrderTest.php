<?php

use App\Enums\ListingStatus;
use App\Models\LedgerEntry;
use App\Models\Listing;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Services\Payments\FakePaymentProvider;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.expires_minutes' => 30]);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first(); // Tunde: verified, can take payments
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create();
    Sanctum::actingAs($this->buyer);
});

function buy(?Listing $listing = null, array $extra = []): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/orders', array_merge([
        'listing_id' => ($listing ?? test()->iphone)->id,
        'delivery_method' => 'meetup',
    ], $extra));
}

it('places an order, gives payment details and reserves the item', function () {
    $res = buy()->assertCreated()
        ->assertJsonPath('data.status', 'pending_payment')
        ->assertJsonPath('data.role', 'buying')
        ->assertJsonPath('data.itemAmount', 68_500_000)
        ->assertJsonPath('data.payment.amount', 68_500_000)
        ->assertJsonPath('data.payment.bankName', 'Rezlify Test Bank')
        ->assertJsonMissingPath('data.feeAmount');

    expect($res->json('data.payment.accountNumber'))->toStartWith('99')
        ->and($this->iphone->fresh()->quantity)->toBe(0);

    // Tapping Buy now again gives the same order, not a second one.
    expect(buy()->json('data.id'))->toBe($res->json('data.id'));

    // Nobody else can buy it while it's reserved.
    Sanctum::actingAs(User::factory()->create());
    buy()->assertStatus(409);
});

it('holds the money in escrow when the buyer pays, and tells the seller', function () {
    $id = buy()->json('data.id');

    $this->postJson("/api/orders/{$id}/simulate-payment")
        ->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.payment', null);

    expect(LedgerEntry::balance('escrow'))->toBe(68_500_000)
        ->and($this->iphone->fresh()->status)->toBe(ListingStatus::Sold)
        ->and($this->iphone->fresh()->sold_via)->toBe('rezlify');

    $note = Message::where('meta->kind', 'order')->first();
    expect($note->body)->toContain('Order '.Order::find($id)->reference);

    // The seller sees their fee and payout; the buyer doesn't.
    Sanctum::actingAs($this->seller);
    $this->getJson("/api/orders/{$id}")
        ->assertJsonPath('data.role', 'selling')
        ->assertJsonPath('data.feeAmount', 300_000)
        ->assertJsonPath('data.sellerAmount', 68_200_000);
    $this->getJson('/api/me/orders?role=selling')->assertJsonPath('data.0.id', $id);
});

it('accepts a confirmed payment notification once, even if it arrives twice', function () {
    $order = Order::find(buy()->json('data.id'));
    $payment = $order->payments()->first();
    FakePaymentProvider::pay($payment->provider_reference, $payment->amount);

    app('auth')->forgetGuards();
    $this->postJson('/api/webhooks/payments/fake', ['reference' => $payment->provider_reference])->assertOk();
    $this->postJson('/api/webhooks/payments/fake', ['reference' => $payment->provider_reference])->assertOk();

    expect($order->fresh()->status->value)->toBe('paid')
        ->and(LedgerEntry::where('order_id', $order->id)->count())->toBe(1);
});

it('ignores notifications that the provider does not confirm, and partial payments', function () {
    $order = Order::find(buy()->json('data.id'));
    $payment = $order->payments()->first();

    app('auth')->forgetGuards();
    $this->postJson('/api/webhooks/payments/fake', ['reference' => $payment->provider_reference])->assertStatus(400);

    FakePaymentProvider::pay($payment->provider_reference, $payment->amount - 100_00);
    $this->postJson('/api/webhooks/payments/fake', ['reference' => $payment->provider_reference])->assertOk();

    expect($order->fresh()->status->value)->toBe('pending_payment')
        ->and(LedgerEntry::count())->toBe(0);
});

it('cancels unpaid orders after the time limit and puts the item back', function () {
    $id = buy()->json('data.id');

    $this->travel(31)->minutes();
    $this->artisan('orders:expire')->assertSuccessful();

    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.status', 'cancelled');
    expect($this->iphone->fresh()->quantity)->toBe(1);
});

it('keeps money that arrives after the order closed, for a refund', function () {
    $order = Order::find(buy()->json('data.id'));
    $payment = $order->payments()->first();

    $this->travel(31)->minutes();
    $this->artisan('orders:expire');

    FakePaymentProvider::pay($payment->provider_reference, $payment->amount);
    app('auth')->forgetGuards();
    $this->postJson('/api/webhooks/payments/fake', ['reference' => $payment->provider_reference])->assertOk();

    expect($order->fresh()->status->value)->toBe('cancelled')
        ->and(LedgerEntry::balance('escrow'))->toBe(68_500_000)
        ->and($order->events()->where('note', 'like', '%Needs a refund%')->exists())->toBeTrue();
});

it('lets the buyer cancel before paying', function () {
    $id = buy()->json('data.id');

    $this->postJson("/api/orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($this->iphone->fresh()->quantity)->toBe(1);
    $this->postJson("/api/orders/{$id}/cancel")->assertUnprocessable();
});

it('only sells through Buy now when it is allowed', function () {
    // Your own ad.
    Sanctum::actingAs($this->seller);
    buy()->assertUnprocessable();

    // A seller who isn't verified (Femi's textbook).
    Sanctum::actingAs($this->buyer);
    buy(Listing::where('title', 'like', 'CSC 201%')->first())
        ->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, "can't take payments"));

    // Must say how to get the item.
    $this->postJson('/api/orders', ['listing_id' => $this->iphone->id])->assertJsonValidationErrors(['delivery_method']);
});

it('keeps other people out of an order', function () {
    $id = buy()->json('data.id');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/orders/{$id}")->assertNotFound();
    $this->postJson("/api/orders/{$id}/cancel")->assertNotFound();
});

it('charges the seller 1.5%, never more than ₦3,000', function () {
    // ₦10,000 → ₦150
    expect(Order::amountsFor(1_000_000))->toBe(['item_amount' => 1_000_000, 'fee_amount' => 15_000, 'seller_amount' => 985_000])
        // ₦200,000 → exactly ₦3,000
        ->and(Order::amountsFor(20_000_000)['fee_amount'])->toBe(300_000)
        // ₦5,000,000 → capped at ₦3,000
        ->and(Order::amountsFor(500_000_000)['fee_amount'])->toBe(300_000);
});
