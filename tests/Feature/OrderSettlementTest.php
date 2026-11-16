<?php

use App\Enums\ListingStatus;
use App\Models\LedgerEntry;
use App\Models\Listing;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first(); // Tunde: verified, has a payout account
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create();
});

/** Buyer places an order and pays. Returns the order id. */
function paidOrder(): string
{
    Sanctum::actingAs(test()->buyer);
    $id = test()->postJson('/api/orders', ['listing_id' => test()->iphone->id, 'delivery_method' => 'meetup'])->json('data.id');
    test()->postJson("/api/orders/{$id}/simulate-payment")->assertJsonPath('data.status', 'paid');

    return $id;
}

it('gives the buyer a release code and the right buttons to each side', function () {
    $id = paidOrder();

    $res = $this->getJson("/api/orders/{$id}")
        ->assertJsonPath('data.actions.confirm', true)
        ->assertJsonPath('data.actions.dispute', true)
        ->assertJsonPath('data.actions.handOver', false);
    expect($res->json('data.releaseCode'))->toMatch('/^\d{6}$/');

    Sanctum::actingAs($this->seller);
    $this->getJson("/api/orders/{$id}")
        ->assertJsonPath('data.releaseCode', null)
        ->assertJsonPath('data.actions.handOver', true)
        ->assertJsonPath('data.actions.enterCode', true)
        ->assertJsonPath('data.actions.refund', true)
        ->assertJsonPath('data.actions.confirm', false);

    // Never in the raw model output either.
    expect(Order::find($id)->toArray())->not->toHaveKey('release_code');
});

it('pays the seller when the buyer confirms, minus the fee', function () {
    $id = paidOrder();

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/handed-over")->assertOk()->assertJsonPath('data.status', 'handed_over');
    expect(Order::find($id)->auto_release_at)->not->toBeNull();

    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'released')
        ->assertJsonPath('data.releaseCode', null);

    expect(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('platform_fees'))->toBe(300_000)
        ->and(LedgerEntry::balance('seller_payable'))->toBe(0);

    Sanctum::actingAs($this->seller);
    $this->getJson("/api/orders/{$id}")
        ->assertJsonPath('data.payout.status', 'successful')
        ->assertJsonPath('data.actions.handOver', false);

    expect(Message::where('meta->kind', 'order')->where('body', 'like', '%is complete%')->exists())->toBeTrue();

    // Can't be confirmed twice.
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$id}/confirm")->assertUnprocessable();
});

it('pays the seller at a meetup with the buyer\'s code, and locks after 5 wrong tries', function () {
    $id = paidOrder();
    $code = $this->getJson("/api/orders/{$id}")->json('data.releaseCode');
    $wrong = $code === '000000' ? '111111' : '000000';

    // Only the seller can enter it.
    $this->postJson("/api/orders/{$id}/release-code", ['code' => $code])->assertForbidden();

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/release-code", ['code' => '12'])->assertJsonValidationErrors(['code']);
    $this->postJson("/api/orders/{$id}/release-code", ['code' => $wrong])
        ->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, '4 tries left'));

    $this->postJson("/api/orders/{$id}/release-code", ['code' => $code])
        ->assertOk()
        ->assertJsonPath('data.status', 'released');

    // A second order: five wrong codes and the right one no longer works.
    Listing::whereKey($this->iphone->id)->update(['status' => ListingStatus::Active, 'quantity' => 1, 'sold_at' => null, 'sold_via' => null]);
    $second = paidOrder();
    $right = $this->getJson("/api/orders/{$second}")->json('data.releaseCode');
    $bad = $right === '000000' ? '111111' : '000000';

    Sanctum::actingAs($this->seller);
    foreach (range(1, 5) as $_) {
        $this->postJson("/api/orders/{$second}/release-code", ['code' => $bad])->assertUnprocessable();
    }
    $this->postJson("/api/orders/{$second}/release-code", ['code' => $right])->assertStatus(429);
    expect(Order::find($second)->status->value)->toBe('paid');
});

it('releases automatically when the buyer reports nothing in time', function () {
    $id = paidOrder();

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/handed-over")->assertOk();

    $this->travel(47)->hours();
    $this->artisan('orders:release-due')->assertSuccessful();
    expect(Order::find($id)->status->value)->toBe('handed_over');

    $this->travel(2)->hours();
    $this->artisan('orders:release-due')->assertSuccessful();

    $order = Order::find($id);
    expect($order->status->value)->toBe('released')
        ->and($order->events()->whereNull('actor_id')->where('to_status', 'confirmed')->exists())->toBeTrue();
});

it('keeps the order confirmed when the payout fails, and retries later', function () {
    config(['rezlify.payments.fake_transfers_fail' => true]);
    $id = paidOrder();

    $this->postJson("/api/orders/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
    expect(LedgerEntry::balance('seller_payable'))->toBe(68_200_000);

    Sanctum::actingAs($this->seller);
    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.payout.status', 'failed');

    config(['rezlify.payments.fake_transfers_fail' => false]);
    $this->artisan('payouts:retry')->assertSuccessful();

    expect(Order::find($id)->status->value)->toBe('released')
        ->and(LedgerEntry::balance('seller_payable'))->toBe(0)
        ->and(LedgerEntry::where('order_id', $id)->where('account', 'platform_fees')->count())->toBe(1);
});

it('lets the seller refund before handover and puts the item back on sale', function () {
    $id = paidOrder();

    $this->postJson("/api/orders/{$id}/refund")->assertForbidden();

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/refund")->assertOk()->assertJsonPath('data.status', 'refunded');

    $listing = $this->iphone->fresh();
    expect($listing->status)->toBe(ListingStatus::Active)
        ->and($listing->quantity)->toBe(1)
        ->and(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('refunds'))->toBe(68_500_000)
        ->and(Order::find($id)->payments()->first()->refunded_amount)->toBe(68_500_000);
});

it('holds the money on a dispute until a moderator decides', function () {
    $id = paidOrder();

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/handed-over")->assertOk();

    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$id}/dispute", ['reason' => 'nope'])->assertJsonValidationErrors(['reason', 'description']);
    $this->postJson("/api/orders/{$id}/dispute", ['reason' => 'not_as_described', 'description' => 'The screen is cracked and Face ID does not work.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'disputed')
        ->assertJsonPath('data.dispute.reason', 'not_as_described')
        ->assertJsonPath('data.actions.confirm', false);

    // The timer stops: nothing is auto-released.
    $this->travel(3)->days();
    $this->artisan('orders:release-due');
    expect(Order::find($id)->status->value)->toBe('disputed');

    // Normal users can't resolve (admin routes are hidden from them).
    $this->postJson("/api/admin/orders/{$id}/resolve", ['outcome' => 'refund', 'note' => 'Photos show damage'])->assertNotFound();

    $moderator = User::factory()->create(['role' => 'moderator']);
    Sanctum::actingAs($moderator);
    $this->getJson('/api/admin/orders?status=disputed')->assertOk()->assertJsonPath('data.0.id', $id);
    $detail = $this->getJson("/api/admin/orders/{$id}")
        ->assertOk()
        ->assertJsonPath('data.dispute.reason', 'not_as_described')
        ->assertJsonPath('data.history.0.by', $this->buyer->name);
    expect(collect($detail->json('chat'))->pluck('body')->implode(' '))->toContain('reported a problem');
    $this->postJson("/api/admin/orders/{$id}/resolve", ['outcome' => 'refund', 'note' => 'Photos show damage'])
        ->assertOk()
        ->assertJsonPath('data.status', 'refunded')
        ->assertJsonPath('data.dispute.status', 'resolved_buyer');

    // Decided once only.
    $this->postJson("/api/admin/orders/{$id}/resolve", ['outcome' => 'release', 'note' => 'Changed my mind'])->assertUnprocessable();
    expect(LedgerEntry::balance('refunds'))->toBe(68_500_000);
});

it('pays the seller when a moderator rules for them', function () {
    $id = paidOrder();
    $this->postJson("/api/orders/{$id}/dispute", ['reason' => 'not_received', 'description' => 'Seller has not shown up for two days.'])->assertOk();

    Sanctum::actingAs(User::factory()->create(['role' => 'moderator']));
    $this->postJson("/api/admin/orders/{$id}/resolve", ['outcome' => 'release', 'note' => 'Delivery receipt confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'released')
        ->assertJsonPath('data.payout.status', 'successful');

    expect(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('platform_fees'))->toBe(300_000);
});

it('keeps other people out of settlement actions', function () {
    $id = paidOrder();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/orders/{$id}/confirm")->assertNotFound();
    $this->postJson("/api/orders/{$id}/handed-over")->assertNotFound();
    $this->postJson("/api/orders/{$id}/release-code", ['code' => '123456'])->assertNotFound();

    // The buyer can't mark their own order handed over.
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$id}/handed-over")->assertForbidden();
});
