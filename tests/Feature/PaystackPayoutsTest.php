<?php

use App\Models\PayoutAccount;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SiteOrderPayout;
use App\Models\User;
use App\Services\Payments\PaystackTransfers;
use App\Services\Payments\SiteOrderPayouts;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function ppAccount(): PayoutAccount
{
    return PayoutAccount::create([
        'user_id' => User::factory()->create()->id,
        'bank_code' => '058',
        'bank_name' => 'GTBank',
        'account_number' => '0123456789',
        'account_name' => 'ZURI FOODS',
        'is_default' => true,
    ]);
}

/** A real order and a payout for it that Paystack is still working on. */
function ppProcessing(string $reference, string $siteName): SiteOrderPayout
{
    $owner = User::factory()->create();
    Sanctum::actingAs($owner);
    test()->postJson('/api/me/site', ['template_key' => 'anchor', 'title' => 'Zuri', 'name' => $siteName])->assertCreated();
    $order = SiteOrder::forceCreate(['site_id' => Site::firstWhere('name', $siteName)->id, 'code' => 'ABC123', 'customer_name' => 'Ada', 'phone' => '08012345678', 'delivery_method' => 'pickup', 'subtotal' => 100000]);

    return SiteOrderPayout::create(['site_order_id' => $order->id, 'user_id' => $owner->id, 'amount' => 100000, 'status' => 'processing', 'provider_reference' => $reference]);
}

beforeEach(function () {
    config(['services.paystack.secret_key' => 'sk_test_x', 'services.paystack.base_url' => 'https://api.paystack.co']);
});

it('registers the bank account with Paystack once, then pays it', function () {
    Http::fake([
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_abc']]),
        '*/transfer' => Http::response(['status' => true, 'data' => ['status' => 'success']]),
    ]);
    $account = ppAccount();

    $one = app(PaystackTransfers::class)->send($account, 500000, 'rzsp-aaaaaaaaaaaaaaaa-1', 'Order A');
    $two = app(PaystackTransfers::class)->send($account->fresh(), 200000, 'rzsp-aaaaaaaaaaaaaaaa-2', 'Order B');

    expect($one->succeeded())->toBeTrue()->and($two->succeeded())->toBeTrue();
    expect($account->fresh()->paystack_recipient)->toBe('RCP_abc');
    Http::assertSentCount(3);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/transfer') && $r['amount'] === 500000 && $r['recipient'] === 'RCP_abc' && $r['source'] === 'balance');
});

it('treats a transfer Paystack is still working on as processing', function () {
    Http::fake([
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_abc']]),
        '*/transfer' => Http::response(['status' => true, 'data' => ['status' => 'pending']]),
    ]);

    $r = app(PaystackTransfers::class)->send(ppAccount(), 100000, 'rzsp-bbbbbbbbbbbbbbbb-1', 'Order');

    expect($r->status)->toBe('processing')->and($r->succeeded())->toBeFalse()->and($r->failed())->toBeFalse();
});

it('reports a transfer that needs an approval code as failed, with what to change', function () {
    Http::fake([
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_abc']]),
        '*/transfer' => Http::response(['status' => true, 'data' => ['status' => 'otp']]),
    ]);

    $r = app(PaystackTransfers::class)->send(ppAccount(), 100000, 'rzsp-cccccccccccccccc-1', 'Order');

    expect($r->failed())->toBeTrue()->and($r->message)->toContain('Confirm transfers');
});

it('reports Paystack refusing the money (not enough balance) as failed so the next run tries again', function () {
    Http::fake([
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_abc']]),
        '*/transfer' => Http::response(['status' => false, 'message' => 'Your balance is not enough to fulfil this request'], 400),
    ]);

    $r = app(PaystackTransfers::class)->send(ppAccount(), 100000, 'rzsp-dddddddddddddddd-1', 'Order');

    expect($r->failed())->toBeTrue()->and($r->message)->toContain('balance');
});

it('finishes a processing payout only after asking Paystack, not from the notice alone', function () {
    $payout = ppProcessing('rzsp-eeeeeeeeeeeeeeee-1', 'payshop');

    // First answer: still on its way. Second answer: done.
    Http::fake(['*/transfer/verify/*' => Http::sequence()
        ->push(['status' => true, 'data' => ['status' => 'pending']])
        ->push(['status' => true, 'data' => ['status' => 'success']])]);

    expect(app(SiteOrderPayouts::class)->settleReference('rzsp-eeeeeeeeeeeeeeee-1'))->toBe('processing');
    expect(app(SiteOrderPayouts::class)->settleReference('rzsp-eeeeeeeeeeeeeeee-1'))->toBe('successful');
    expect($payout->fresh()->sent_at)->not->toBeNull();
});

it('marks a transfer that failed at the bank as failed so it is sent again', function () {
    $payout = ppProcessing('rzsp-ffffffffffffffff-1', 'payshop');
    Http::fake(['*/transfer/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'reversed']])]);

    expect(app(SiteOrderPayouts::class)->settleReference('rzsp-ffffffffffffffff-1'))->toBe('failed');
    expect($payout->fresh()->failure_reason)->not->toBeNull();
});

it('takes the webhook only with a valid signature, and updates the payout from Paystack\'s own answer', function () {
    $payout = ppProcessing('rzsp-gggggggggggggggg-1', 'payshop');
    Http::fake(['*/transfer/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success']])]);
    $body = json_encode(['event' => 'transfer.success', 'data' => ['reference' => 'rzsp-gggggggggggggggg-1']]);

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'wrong'], $body)->assertStatus(401);
    expect($payout->fresh()->status)->toBe('processing');

    $sig = hash_hmac('sha512', $body, 'sk_test_x');
    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sig], $body)->assertOk();
    expect($payout->fresh()->status)->toBe('successful');
});

it('lets staff switch customer online payments off, while Rezlify\'s own charges keep the key', function () {
    expect(\App\Services\Payments\Paystack::customersCanPay())->toBeTrue();

    Setting::set('site_online_payments', 'off');

    expect(\App\Services\Payments\Paystack::customersCanPay())->toBeFalse()
        ->and(\App\Services\Payments\Paystack::enabled())->toBeTrue();
});
