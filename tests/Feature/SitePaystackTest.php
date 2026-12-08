<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteOrder;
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
function fakePaystack(string $verifyStatus = 'success', int $amount = PAYSTACK_TOTAL, bool $startFails = false): void
{
    $GLOBALS['paystack'] = ['verify' => $verifyStatus, 'amount' => $amount, 'startFails' => $startFails];

    Http::fake([
        'api.paystack.co/transaction/initialize' => fn () => $GLOBALS['paystack']['startFails']
            ? Http::response(['status' => false, 'message' => 'Down'], 500)
            : Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => 'ref']]),
        'api.paystack.co/transaction/verify/*' => fn () => Http::response(['status' => true, 'data' => ['status' => $GLOBALS['paystack']['verify'], 'amount' => $GLOBALS['paystack']['amount'], 'currency' => 'NGN']]),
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

it('flags a refund when payment arrives after the order expired, or the owner cancels a paid order', function () {
    $order = placePaidOrder($this);
    fakePaystack('abandoned');
    $this->travel(31)->minutes();
    $this->artisan('siteorders:expire')->assertSuccessful();
    expect($order->fresh()->payment_status)->toBe('expired');

    fakePaystack();
    paystackNotice($this, $order->payment_reference)->assertOk();
    expect($order->fresh()->payment_status)->toBe('refund_due');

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
    expect($paid->fresh()->payment_status)->toBe('refund_due');
});

it('keeps settling orders directly with the business when Paystack is not set up', function () {
    config(['services.paystack.secret_key' => null]);
    Http::fake();
    $headers = payBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', payer(['email' => null]), $headers)->assertCreated()->assertJsonMissingPath('payment');
    expect(SiteOrder::first()->payment_status)->toBe('unpaid');
    Http::assertNothingSent();
});
