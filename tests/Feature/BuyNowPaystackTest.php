<?php

use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\Order;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Models\Setting;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'rezlify.payments.provider' => 'fake', 'rezlify.payments.site_payouts' => 'paystack',
        'services.paystack.secret_key' => 'sk_test_x', 'services.paystack.base_url' => 'https://api.paystack.co',
    ]);
    Mail::fake();
    app()['env'] = 'staging';
    Setting::set('buy_now_paystack', 'on');
    $this->seed(StateCitySeeder::class);
    $city = City::query()->first();

    $this->seller = User::factory()->create();
    $this->seller->forceFill(['verified_at' => now()])->save();
    PayoutAccount::create([
        'user_id' => $this->seller->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789',
        'account_last4' => '6789', 'account_name' => 'Test Seller', 'is_default' => true,
    ])->forceFill(['verified_at' => now()])->save();

    $category = Category::create(['name' => 'Phones', 'slug' => 'bn-test-phones']);
    $this->phone = (new Listing)->forceFill([
        'user_id' => $this->seller->id, 'category_id' => $category->id, 'title' => 'A test phone', 'description' => 'For the test.',
        'price' => 5_000_000, 'condition' => 'brand_new', 'quantity' => 1, 'delivery_options' => ['meetup'],
        'state_id' => $city->state_id, 'city_id' => $city->id, 'status' => 'active', 'published_at' => now(),
    ]);
    $this->phone->save();
    $this->buyer = User::factory()->create();

    // What Paystack will say; each test changes it.
    $this->paystack = (object) ['charge' => 'abandoned', 'transfer' => 'success', 'lookup' => null, 'down' => false];
    $paystack = $this->paystack;
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($paystack) {
        $url = $request->url();
        $ok = fn (array $data) => Http::response(['status' => true, 'data' => $data]);

        return match (true) {
            str_contains($url, '/transaction/initialize') => $ok(['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => $request['reference']]),
            str_contains($url, '/transaction/verify/') => $ok(['status' => $paystack->charge, 'amount' => 5_000_000, 'currency' => 'NGN']),
            str_contains($url, '/refund') => $ok(['status' => 'pending']),
            str_contains($url, '/transferrecipient') => $ok(['recipient_code' => 'RCP_1']),
            str_contains($url, '/transfer/verify/') => $paystack->lookup ? $ok(['status' => $paystack->lookup]) : Http::response(['status' => false, 'message' => 'Transfer not found'], 404),
            str_ends_with($url, '/transfer') => $paystack->down ? throw new \Illuminate\Http\Client\ConnectionException('timeout') : $ok(['status' => $paystack->transfer]),
            default => Http::response([], 500),
        };
    });
});

function bnOrder(): Order
{
    Sanctum::actingAs(test()->buyer);
    $id = test()->postJson('/api/orders', ['listing_id' => test()->phone->id, 'delivery_method' => 'meetup'])->assertCreated()->json('data.id');

    return Order::findOrFail($id);
}

function bnNotice(string $event, string $reference): void
{
    $body = json_encode(['event' => $event, 'data' => ['reference' => $reference]]);
    test()->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_x')], $body)->assertOk();
}

/** Transfers asked of Paystack so far. */
function bnTransfers(): int
{
    return Http::recorded(fn ($r) => str_ends_with($r->url(), '/transfer'))->count();
}

function bnPaid(): Order
{
    $order = bnOrder();
    test()->paystack->charge = 'success';
    bnNotice('charge.success', $order->reference);

    return $order->fresh();
}

it('stays closed until an admin switches it on', function () {
    Setting::set('buy_now_paystack', 'off');
    Sanctum::actingAs($this->buyer);

    expect($this->phone->fresh()->canBuyNow())->toBeFalse();
    $this->postJson('/api/orders', ['listing_id' => $this->phone->id, 'delivery_method' => 'meetup'])->assertStatus(422);
});

it('sends the buyer to Paystack and gives no bank account', function () {
    Sanctum::actingAs($this->buyer);
    $this->postJson('/api/orders', ['listing_id' => $this->phone->id, 'delivery_method' => 'meetup'])
        ->assertCreated()
        ->assertJsonPath('data.payment.method', 'paystack')
        ->assertJsonPath('data.payment.payUrl', 'https://checkout.paystack.com/abc123')
        ->assertJsonPath('data.payment.accountNumber', null);

    // Fee 1.5% = ₦750. Paystack's charge = 1.5% plus ₦100 = ₦850, from the seller.
    $order = Order::firstOrFail();
    expect([$order->fee_amount, $order->processor_fee, $order->seller_amount])->toBe([75_000, 85_000, 4_840_000]);
});

it('can have Rezlify cover the Paystack charge instead', function () {
    Setting::set('buy_now_fee_payer', 'rezlify');
    $order = bnOrder();

    expect([$order->processor_fee, $order->seller_amount])->toBe([0, 4_925_000]);
});

it('counts the money only when Paystack confirms it', function () {
    $order = bnOrder();
    bnNotice('charge.success', $order->reference); // Paystack still says it isn't paid
    expect($order->fresh()->status->value)->toBe('pending_payment');

    $this->paystack->charge = 'success';
    bnNotice('charge.success', $order->reference);
    bnNotice('charge.success', $order->reference);

    expect($order->fresh()->status->value)->toBe('paid')
        ->and($order->ledgerEntries()->where('account', 'escrow')->count())->toBe(1);
});

it('confirms as soon as the buyer is back on the order page', function () {
    $order = bnOrder();
    $this->paystack->charge = 'success';

    $this->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('data.status', 'paid');
});

it('sends a late payment straight back', function () {
    $order = bnOrder();
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$order->id}/cancel")->assertOk();
    $this->paystack->charge = 'success';
    bnNotice('charge.success', $order->reference);
    bnNotice('charge.success', $order->reference);

    expect($order->payments()->first()->fresh()->refunded_amount)->toBe(5_000_000)
        ->and(Http::recorded(fn ($r) => str_contains($r->url(), '/refund'))->count())->toBe(1)
        ->and($this->phone->fresh()->quantity)->toBe(1);
});

it('pays the seller by Paystack transfer when the buyer confirms', function () {
    $order = bnPaid();
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$order->id}/confirm")->assertOk()->assertJsonPath('data.status', 'released');

    expect($order->payout()->first()->status->value)->toBe('successful')
        ->and($order->payout()->first()->amount)->toBe(4_840_000)
        ->and($order->ledgerEntries()->where('account', 'processor_fees')->sum('amount'))->toEqual(85_000);
});

it('waits for Paystack to finish a transfer, then completes the order', function () {
    $order = bnPaid();
    $this->paystack->transfer = 'pending';
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$order->id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');

    $reference = $order->payout()->first()->provider_reference;
    $this->paystack->lookup = 'success';
    bnNotice('transfer.success', $reference);
    bnNotice('transfer.success', $reference);

    expect($order->fresh()->status->value)->toBe('released');
});

it('never pays twice when a transfer timed out but had gone through', function () {
    $order = bnPaid();
    $this->paystack->down = true;
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$order->id}/confirm")->assertOk();
    expect($order->payout()->first()->status->value)->toBe('failed');

    $this->paystack->down = false;
    $this->paystack->lookup = 'success';
    $this->artisan('payouts:retry')->assertSuccessful();

    expect($order->fresh()->status->value)->toBe('released')
        ->and(bnTransfers())->toBe(0);
});

it('sends again when Paystack never got the transfer', function () {
    $order = bnPaid();
    $this->paystack->down = true;
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$order->id}/confirm")->assertOk();

    $this->paystack->down = false;
    $this->artisan('payouts:retry')->assertSuccessful();

    expect($order->fresh()->status->value)->toBe('released');
});

it('refunds through Paystack when the seller cannot deliver', function () {
    $order = bnPaid();
    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$order->id}/refund")->assertOk()->assertJsonPath('data.status', 'refunded');

    Http::assertSent(fn ($r) => str_contains($r->url(), '/refund') && $r['amount'] === 5_000_000 && $r['transaction'] === $order->reference);
});

it('emails staff when a buyer reports a problem', function () {
    Notification::fake();
    config(['rezlify.admin_emails' => ['boss@example.com']]);
    $order = bnPaid();
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$order->id}/dispute", ['reason' => 'damaged', 'description' => 'The screen is cracked badly.'])->assertOk();

    Notification::assertSentOnDemand(\App\Notifications\RezlifyEmail::class, fn ($n) => $n->kind === 'order_disputed_admin');
});
