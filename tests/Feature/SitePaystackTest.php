<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\PayoutAccount;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\SiteOrder;
use App\Models\SiteOrderPayout;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const PAYSTACK_TOTAL = 4225000; // 2 shirts at ₦18,000 and 2.5 kg of rice at ₦2,500

beforeEach(function () {
    config(['services.paystack.secret_key' => 'sk_test_secret']);
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop([
        'name' => 'Tunde Fashion', 'description' => 'Clothes.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '3 Market Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->owner = $shop->user->fresh();

    $this->site = $shop->site()->create(['template_key' => 'fresh', 'mode' => 'light', 'title' => 'Tunde Fashion', 'name' => 'tundefashion']);
    $this->site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home'])->sections()->create(['type' => 'hero', 'variant' => 'a', 'content' => []]);
    $this->site->publish();

    $this->shirt = $this->site->products()->create(['name' => 'Ankara shirt', 'slug' => 'ankara-shirt', 'price' => 1500000]);
    $size = $this->shirt->addOption('Size', 'size', ['M', 'L']);
    $this->medium = $this->shirt->variantFor([$size->values()->first()->id]);
    $this->medium->update(['stock' => 5, 'price' => 1800000]);
    $this->rice = $this->site->products()->create(['name' => 'Rice', 'slug' => 'rice', 'price' => 250000, 'unit' => 'kg', 'min_quantity' => 0.5, 'quantity_step' => 0.5, 'stock' => 20]);
    // Online payment is only offered when there is a verified account to pay into.
    bankAccount($this->owner);
});

function payBasket($test): array
{
    $token = $test->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $test->shirt->id, 'variant_id' => $test->medium->id, 'quantity' => 2])->assertCreated()->json('token');
    $test->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $test->rice->id, 'quantity' => 2.5], ['X-Basket-Token' => $token])->assertCreated();

    return ['X-Basket-Token' => $token];
}

function payer(array $over = []): array
{
    return $over + ['customer_name' => 'Ada Obi', 'phone' => '0803 123 4567', 'email' => 'ada@example.com', 'delivery_method' => 'pickup'];
}

/**
 * Paystack's answers. Laravel keeps the first matching fake, so the answers live in a variable the fake reads:
 * calling this again simply changes what Paystack says next.
 */
function fakePaystack(string $verifyStatus = 'success', int $amount = PAYSTACK_TOTAL, bool $startFails = false, int $fees = 0, bool $refundFails = false): void
{
    $GLOBALS['paystack'] = ['verify' => $verifyStatus, 'amount' => $amount, 'startFails' => $startFails, 'fees' => $fees, 'refundFails' => $refundFails];

    Http::fake([
        'api.paystack.co/transaction/initialize' => fn () => $GLOBALS['paystack']['startFails']
            ? Http::response(['status' => false, 'message' => 'Down'], 500)
            : Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => 'ref']]),
        'api.paystack.co/refund' => fn () => $GLOBALS['paystack']['refundFails']
            ? Http::response(['status' => false, 'message' => 'Down'], 500)
            : Http::response(['status' => true, 'data' => ['status' => 'pending']]),
        'api.paystack.co/transaction/verify/*' => fn () => Http::response(['status' => true, 'data' => ['status' => $GLOBALS['paystack']['verify'], 'amount' => $GLOBALS['paystack']['amount'], 'currency' => 'NGN', 'fees' => $GLOBALS['paystack']['fees']]]),
    ]);
}

/** A notice as Paystack sends it: signed with HMAC-SHA512 of the raw body. */
function paystackNotice($test, string $reference, ?string $signature = null)
{
    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);
    $signature ??= hash_hmac('sha512', $body, 'sk_test_secret');

    return $test->call('POST', '/api/webhooks/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
}

function placePaidOrder($test): SiteOrder
{
    fakePaystack();
    $headers = payBasket($test);
    $test->postJson('/api/sites/tundefashion/checkout', payer(), $headers)->assertCreated();

    return SiteOrder::first();
}

it('sends the customer to Paystack, and holds the order until they pay', function () {
    fakePaystack();
    Notification::fake();
    $headers = payBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', payer(), $headers)
        ->assertCreated()
        ->assertJsonPath('payment.url', 'https://checkout.paystack.com/abc123');

    $order = SiteOrder::first();
    expect($order->payment_status)->toBe('pending')
        ->and($order->payment_reference)->toStartWith('rzs_')
        ->and($order->payment_expires_at)->not->toBeNull()
        ->and($this->medium->fresh()->stock)->toBe(3.0);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
        && $request['amount'] === PAYSTACK_TOTAL && $request['email'] === 'ada@example.com' && $request['reference'] === $order->payment_reference
        && str_contains($request['callback_url'], 'tundefashion') && str_contains($request['callback_url'], $order->code));

    // Not the owner's business until paid.
    Notification::assertNothingSent();
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/orders')->assertJsonCount(0, 'data');
});

it('needs an email to pay online, and gives the stock back if Paystack cannot start the payment', function () {
    fakePaystack();
    $headers = payBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', payer(['email' => null]), $headers)->assertJsonValidationErrors('email');

    fakePaystack(startFails: true);
    $this->postJson('/api/sites/tundefashion/checkout', payer(), $headers)->assertJsonValidationErrors('payment');

    expect(SiteOrder::first()->payment_status)->toBe('expired')
        ->and(SiteOrder::first()->status)->toBe('cancelled')
        ->and($this->medium->fresh()->stock)->toBe(5.0);
});

it('marks the order paid when Paystack says so, tells the owner and the customer once, and shows it to the owner', function () {
    $order = placePaidOrder($this);
    Notification::fake();

    paystackNotice($this, $order->payment_reference)->assertOk();
    paystackNotice($this, $order->payment_reference)->assertOk();

    $order->refresh();
    expect($order->payment_status)->toBe('paid')->and($order->amount_paid)->toBe(PAYSTACK_TOTAL)->and($order->paid_at)->not->toBeNull();
    Notification::assertSentToTimes($this->owner, RezlifyEmail::class, 1);
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/orders')->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_status', 'paid');
});

it('ignores a notice with a wrong signature, and one for an order that is not ours', function () {
    $order = placePaidOrder($this);

    paystackNotice($this, $order->payment_reference, 'not-the-signature')->assertUnauthorized();
    expect($order->fresh()->payment_status)->toBe('pending');

    paystackNotice($this, 'rzs_unknown')->assertOk();
});

it('does not trust the notice when Paystack does not confirm the payment', function () {
    $order = placePaidOrder($this);
    fakePaystack('abandoned');

    paystackNotice($this, $order->payment_reference)->assertOk();
    expect($order->fresh()->payment_status)->toBe('pending');

    // Or confirms too little.
    fakePaystack('success', 1000);
    paystackNotice($this, $order->payment_reference)->assertOk();
    expect($order->fresh()->payment_status)->toBe('pending');
});

it('settles an order when the customer comes back before the notice arrives', function () {
    $order = placePaidOrder($this);

    $this->getJson("/api/sites/tundefashion/orders/{$order->code}?phone=08031234567")
        ->assertOk()
        ->assertJsonPath('data.payment_status', 'paid');
    expect($order->fresh()->payment_status)->toBe('paid');
});

it('cancels orders that were never paid and puts the stock back, but not ones that were paid', function () {
    $order = placePaidOrder($this);
    fakePaystack('abandoned');
    $this->travel(31)->minutes();

    $this->artisan('siteorders:expire')->assertSuccessful();
    $order->refresh();
    expect($order->payment_status)->toBe('expired')->and($order->status)->toBe('cancelled')->and($this->medium->fresh()->stock)->toBe(5.0);

    // Paid, but the notice got lost: found by asking Paystack, so the order is kept.
    $this->travelBack();
    $this->medium->update(['stock' => 5]);
    $this->rice->update(['stock' => 20]);
    fakePaystack();
    $headers = payBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', payer(['phone' => '0803 999 0000']), $headers)->assertCreated();
    $second = SiteOrder::where('phone', '!=', $order->phone)->first();
    $this->travel(31)->minutes();

    $this->artisan('siteorders:expire')->assertSuccessful();
    expect($second->fresh()->payment_status)->toBe('paid')->and($second->fresh()->status)->toBe('new');
});

it('refunds the customer when payment arrives after the order expired, or the owner cancels a paid order', function () {
    $order = placePaidOrder($this);
    fakePaystack('abandoned');
    $this->travel(31)->minutes();
    $this->artisan('siteorders:expire')->assertSuccessful();
    expect($order->fresh()->payment_status)->toBe('expired');

    fakePaystack();
    paystackNotice($this, $order->payment_reference)->assertOk();
    expect($order->fresh()->payment_status)->toBe('refunded');

    // A paid order the owner cancels: the customer is owed their money.
    $this->travelBack();
    $this->medium->update(['stock' => 5]);
    $this->rice->update(['stock' => 20]);
    $headers = payBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', payer(['phone' => '0803 999 0000']), $headers)->assertCreated();
    $paid = SiteOrder::where('phone', '!=', $order->phone)->first();
    paystackNotice($this, $paid->payment_reference)->assertOk();

    Sanctum::actingAs($this->owner);
    $this->patchJson("/api/me/site/orders/{$paid->id}", ['status' => 'cancelled'])->assertOk();
    expect($paid->fresh()->payment_status)->toBe('refunded');
});

it('keeps settling orders directly with the business when Paystack is not set up', function () {
    config(['services.paystack.secret_key' => null]);
    Http::fake();
    $headers = payBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', payer(['email' => null]), $headers)->assertCreated()->assertJsonMissingPath('payment');
    expect(SiteOrder::first()->payment_status)->toBe('unpaid');
    Http::assertNothingSent();
});


// ---- Paying the business ----

/** A paid order the owner has marked done, with Paystack charging us $fees. */
function doneOrder($test, int $fees = 0): SiteOrder
{
    fakePaystack(fees: $fees);
    $headers = payBasket($test);
    $test->postJson('/api/sites/tundefashion/checkout', payer(), $headers)->assertCreated();
    $order = SiteOrder::first();
    paystackNotice($test, $order->payment_reference)->assertOk();

    $order = $order->fresh();
    $order->moveTo('confirmed');
    $order->fresh()->moveTo('completed');

    return $order->fresh();
}

function bankAccount($owner): PayoutAccount
{
    if ($owner->defaultPayoutAccount()->exists()) {
        return $owner->defaultPayoutAccount;
    }
    $account = new PayoutAccount(['user_id' => $owner->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Tunde Fashion', 'is_default' => true]);
    $account->forceFill(['verified_at' => now()])->save();

    return $account;
}

it('keeps nothing for Rezlify by default, and takes Paystack\'s charge from the business', function () {
    $order = doneOrder($this, fees: 63_375);

    expect($order->rezlify_fee)->toBe(0)
        ->and($order->provider_fee)->toBe(63_375)
        ->and($order->owner_amount)->toBe(PAYSTACK_TOTAL - 63_375)
        ->and($order->release_at->between(now()->addHours(23), now()->addHours(25)))->toBeTrue();
});

it('follows the settings the admin changes: a fee percent, and Rezlify paying Paystack\'s charge', function () {
    Setting::set('site_order_fee_percent', '2.5');
    Setting::set('site_order_fee_payer', 'rezlify');
    Setting::set('site_order_release_hours', '0');

    $order = doneOrder($this, fees: 63_375);

    expect($order->rezlify_fee)->toBe((int) round(PAYSTACK_TOTAL * 0.025))
        ->and($order->owner_amount)->toBe(PAYSTACK_TOTAL - $order->rezlify_fee)
        ->and($order->release_at->lte(now()->addSecond()))->toBeTrue();
});

it('pays the business once the waiting time is over, and only once', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    bankAccount($this->owner);
    $order = doneOrder($this, fees: 63_375);

    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::count())->toBe(0); // too early

    $this->travel(25)->hours();
    $this->artisan('siteorders:payout');
    $this->artisan('siteorders:payout');

    $payout = SiteOrderPayout::first();
    expect(SiteOrderPayout::count())->toBe(1)
        ->and($payout->status)->toBe('successful')
        ->and($payout->amount)->toBe(PAYSTACK_TOTAL - 63_375)
        ->and($payout->sent_at)->not->toBeNull();

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/orders')
        ->assertJsonPath('data.0.earnings.you_receive', PAYSTACK_TOTAL - 63_375)
        ->assertJsonPath('data.0.earnings.payment_fee', 63_375)
        ->assertJsonPath('data.0.earnings.payout_status', 'successful');
});

it('waits for a bank account, and pays as soon as the business adds one', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    doneOrder($this);
    PayoutAccount::query()->delete(); // the owner removed the account after the customer paid
    $this->travel(25)->hours();

    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::first()->status)->toBe('failed')->and(SiteOrderPayout::first()->failure_reason)->toBe('No bank account on file');

    bankAccount($this->owner);
    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::count())->toBe(1)->and(SiteOrderPayout::first()->status)->toBe('successful');
});

it('tries again when the bank transfer fails', function () {
    bankAccount($this->owner);
    doneOrder($this);
    $this->travel(25)->hours();

    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => true]);
    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::first()->status)->toBe('failed');

    config(['rezlify.payments.fake_transfers_fail' => false]);
    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::count())->toBe(1)->and(SiteOrderPayout::first()->status)->toBe('successful');
});

it('never pays out an order that is not paid, not done, or was cancelled', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    bankAccount($this->owner);

    // Paid but only confirmed, not done.
    fakePaystack();
    $headers = payBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', payer(), $headers)->assertCreated();
    $order = SiteOrder::first();
    paystackNotice($this, $order->payment_reference)->assertOk();
    $order->fresh()->moveTo('confirmed');
    $this->travel(200)->hours();
    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::count())->toBe(0);

    // Cancelled after payment: refund due, no payout.
    $order->fresh()->moveTo('cancelled');
    $this->artisan('siteorders:payout');
    expect(SiteOrderPayout::count())->toBe(0)->and($order->fresh()->payment_status)->toBe('refund_due');
});

it('shows the owner what is waiting, on its way and paid out', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    // The owner starts with no bank account; one is needed for the customer to pay online, and it is gone again afterwards.
    PayoutAccount::query()->delete();
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/earnings')->assertOk()->assertJsonPath('data.has_bank_account', false)->assertJsonPath('data.waiting', 0);

    bankAccount($this->owner);
    $order = doneOrder($this);
    PayoutAccount::query()->delete();
    $this->getJson('/api/me/site/earnings')
        ->assertJsonPath('data.on_its_way', PAYSTACK_TOTAL)->assertJsonPath('data.paid_out', 0)->assertJsonPath('data.release_hours', 24);

    bankAccount($this->owner);
    $this->travel(25)->hours();
    $this->artisan('siteorders:payout');
    $this->getJson('/api/me/site/earnings')
        ->assertJsonPath('data.has_bank_account', true)->assertJsonPath('data.on_its_way', 0)->assertJsonPath('data.paid_out', PAYSTACK_TOTAL)
        ->assertJsonPath('data.recent.0.code', $order->code)->assertJsonPath('data.recent.0.status', 'successful');
});

it('sends the money back through Paystack, tells the customer once, and tries again if Paystack is down', function () {
    $order = placePaidOrder($this);
    paystackNotice($this, $order->payment_reference)->assertOk();
    Notification::fake();
    fakePaystack(refundFails: true);

    Sanctum::actingAs($this->owner);
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'cancelled'])->assertOk();
    expect($order->fresh()->payment_status)->toBe('refund_due');
    Notification::assertNothingSent();

    fakePaystack();
    $this->artisan('siteorders:refund')->assertSuccessful();
    $this->artisan('siteorders:refund')->assertSuccessful();

    expect($order->fresh()->payment_status)->toBe('refunded')->and($order->fresh()->refunded_at)->not->toBeNull();
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refund') && $r['transaction'] === $order->payment_reference && $r['amount'] === PAYSTACK_TOTAL);
});

it('emails the customer when the business confirms or finishes their order, and when an unpaid one is cancelled', function () {
    Notification::fake();
    $order = placePaidOrder($this);
    paystackNotice($this, $order->payment_reference)->assertOk();
    Notification::fake();

    Sanctum::actingAs($this->owner);
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'confirmed'])->assertOk();
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'completed'])->assertOk();
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 2);

    // Paid and cancelled: the refund email covers it, not a second one saying "cancelled".
    Notification::fake();
    fakePaystack();
    $this->medium->update(['stock' => 5]);
    $headers = payBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', payer(['phone' => '0803 999 0000']), $headers)->assertCreated();
    $second = SiteOrder::where('phone', '!=', $order->phone)->first();
    paystackNotice($this, $second->payment_reference)->assertOk();
    Notification::fake();
    $this->patchJson("/api/me/site/orders/{$second->id}", ['status' => 'cancelled'])->assertOk();
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);
});
