<?php

use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\User;
use App\Support\CardFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function cfSite(string $name): Site
{
    Sanctum::actingAs(User::factory()->create());
    test()->postJson('/api/me/site', ['template_key' => 'anchor', 'title' => 'Zuri', 'name' => $name])->assertCreated();

    return Site::firstWhere('name', $name);
}

function cfOrder(Site $site, int $subtotal = 1000000): SiteOrder
{
    return SiteOrder::forceCreate(['site_id' => $site->id, 'code' => 'ABC123', 'customer_name' => 'Ada', 'phone' => '08012345678', 'delivery_method' => 'pickup', 'subtotal' => $subtotal]);
}

it('adds just enough that Paystack takes its charge and the goods amount is left', function (int $net) {
    $fee = CardFee::surcharge($net);
    $paid = $net + $fee;
    $paystack = $paid < 250_000 ? (int) ceil($paid * 0.015) : min((int) ceil($paid * 0.015) + 10_000, 200_000);

    expect($paid - $paystack)->toBeGreaterThanOrEqual($net)->and($paid - $paystack)->toBeLessThanOrEqual($net + 2);
})->with([100_000, 240_000, 250_000, 500_000, 1_000_000, 5_000_000, 20_000_000, 100_000_000]);

it('adds nothing for nothing, and never more than 2,000 naira', function () {
    expect(CardFee::surcharge(0))->toBe(0)->and(CardFee::surcharge(500_000_000))->toBe(200_000);
});

it('shows and saves who pays the card charge', function () {
    cfSite('zurifoods');

    $this->getJson('/api/me/site/card-fee')->assertOk()->assertJsonPath('data.payer', 'business');
    $this->putJson('/api/me/site/card-fee', ['payer' => 'customer'])->assertOk()->assertJsonPath('data.payer', 'customer');
    $this->getJson('/api/me/site/card-fee')->assertJsonPath('data.payer', 'customer');
    $this->putJson('/api/me/site/card-fee', ['payer' => 'rezlify'])->assertUnprocessable();
});

it('charges the customer the card fee on top when the business asked for that, and keeps it off the business share', function () {
    $site = cfSite('zuribake');
    $site->forceFill(['card_fee_payer' => 'customer'])->save();
    $order = cfOrder($site->fresh());

    $order->startOnlinePayment();
    $order = $order->fresh();
    $extra = CardFee::surcharge(1_000_000);
    expect((int) $order->online_fee)->toBe($extra)->and($order->chargeable())->toBe(1_000_000 + $extra);

    expect($order->markPaid(1_000_000 + $extra, $extra))->toBe(SiteOrder::PAID);
    expect((int) $order->fresh()->owner_amount)->toBe(1_000_000);
});

it('does not take a payment short of the fee the customer was told', function () {
    $site = cfSite('zurishort');
    $site->forceFill(['card_fee_payer' => 'customer'])->save();
    $order = cfOrder($site->fresh());
    $order->startOnlinePayment();

    expect($order->fresh()->markPaid(1_000_000, 20_000))->toBeNull();
});

it('takes the card fee from the business share when the business pays it', function () {
    $site = cfSite('zuribiz');
    $site->forceFill(['card_fee_payer' => 'business'])->save();
    $order = cfOrder($site->fresh());

    $order->startOnlinePayment();
    $order = $order->fresh();
    expect((int) $order->online_fee)->toBe(0)->and($order->chargeable())->toBe(1_000_000);

    $order->markPaid(1_000_000, 25_000);
    expect((int) $order->fresh()->owner_amount)->toBe(975_000);
});
