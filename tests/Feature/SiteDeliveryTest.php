<?php

use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sdShop(): Site
{
    config(['services.paystack.secret_key' => null]);

    $user = User::factory()->create();
    $site = new Site(['template_key' => 'anchor', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'sd'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Zuri']])->save();
    Sanctum::actingAs($user);

    return $site;
}

/** Puts one ₦10,000 product in a basket and checks out. Returns the response. */
function sdCheckout($test, Site $site, array $extra = [])
{
    $product = $site->products()->firstOrCreate(['slug' => 'chair'], ['name' => 'Chair', 'price' => 1_000_000, 'track_stock' => false]);
    $token = $test->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $product->id, 'quantity' => 1])->assertCreated()->json('token');

    return $test->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/checkout", $extra + [
        'customer_name' => 'Ada', 'phone' => '08031234567', 'delivery_method' => 'delivery', 'address' => '12 Oba Adesida Road',
    ]);
}

function sdRules(array $over = []): array
{
    return $over + ['enabled' => true, 'flat_fee' => 150_000, 'areas' => [], 'fee_pay' => 'online', 'eta' => 'Within 2 hours'];
}

it('lets the owner save delivery rules and read them back', function () {
    sdShop();

    $this->getJson('/api/me/site/delivery')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.flat_fee', null);

    $this->putJson('/api/me/site/delivery', sdRules(['flat_fee' => 300_000, 'areas' => [['name' => 'Akure town', 'fee' => 100_000]], 'fee_pay' => 'rider']))
        ->assertOk()->assertJsonPath('data.areas.0.name', 'Akure town')->assertJsonPath('data.fee_pay', 'rider')->assertJsonPath('data.eta', 'Within 2 hours');

    $this->getJson('/api/me/site/delivery')->assertOk()->assertJsonPath('data.flat_fee', 300_000);
});

it('refuses delivery rules that make no sense', function () {
    sdShop();

    $this->putJson('/api/me/site/delivery', sdRules(['flat_fee' => null]))->assertUnprocessable()->assertJsonValidationErrors('flat_fee');
    $this->putJson('/api/me/site/delivery', sdRules(['areas' => [['name' => 'Akure', 'fee' => 1000], ['name' => 'akure', 'fee' => 2000]]]))->assertUnprocessable()->assertJsonValidationErrors('areas');
    $this->putJson('/api/me/site/delivery', sdRules(['fee_pay' => 'cash']))->assertUnprocessable()->assertJsonValidationErrors('fee_pay');
    $this->putJson('/api/me/site/delivery', sdRules(['flat_fee' => -5]))->assertUnprocessable()->assertJsonValidationErrors('flat_fee');
    $this->putJson('/api/me/site/delivery', ['enabled' => false, 'fee_pay' => 'online'])->assertOk();
});

it('adds a delivery fee paid with the order', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules())->assertOk();

    $order = sdCheckout($this, $site)->assertCreated()->json('data');

    expect($order['subtotal'])->toBe(1_000_000)
        ->and($order['delivery_fee'])->toBe(150_000)
        ->and($order['delivery_fee_online'])->toBeTrue()
        ->and($order['total'])->toBe(1_150_000)
        ->and($order['pay_rider'])->toBe(0)
        ->and($order['delivery_eta'])->toBe('Within 2 hours');
});

it('leaves a rider fee out of the total', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules(['fee_pay' => 'rider']))->assertOk();

    $order = sdCheckout($this, $site)->assertCreated()->json('data');

    expect($order['total'])->toBe(1_000_000)->and($order['pay_rider'])->toBe(150_000)->and($order['delivery_fee_online'])->toBeFalse();
});

it('charges nothing extra for pickup', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules())->assertOk();

    $order = sdCheckout($this, $site, ['delivery_method' => 'pickup', 'address' => null])->assertCreated()->json('data');

    expect($order['delivery_fee'])->toBe(0)->and($order['total'])->toBe(1_000_000);
});

it('works out the fee by area and ignores what the browser says', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules(['flat_fee' => 300_000, 'areas' => [['name' => 'Akure town', 'fee' => 100_000]]]))->assertOk();

    sdCheckout($this, $site, ['delivery_area' => 'Mars'])->assertUnprocessable()->assertJsonValidationErrors('delivery_area');
    sdCheckout($this, $site)->assertUnprocessable()->assertJsonValidationErrors('delivery_area');

    $town = sdCheckout($this, $site, ['delivery_area' => 'akure town', 'delivery_fee' => 1])->assertCreated()->json('data');
    expect($town['delivery_fee'])->toBe(100_000)->and($town['delivery_area'])->toBe('Akure town');

    $other = sdCheckout($this, $site, ['delivery_area' => 'other'])->assertCreated()->json('data');
    expect($other['delivery_fee'])->toBe(300_000);
});

it('refuses delivery when the shop only does pickup', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', ['enabled' => false, 'fee_pay' => 'online'])->assertOk();

    sdCheckout($this, $site)->assertUnprocessable()->assertJsonValidationErrors('delivery_area');
    sdCheckout($this, $site, ['delivery_method' => 'pickup', 'address' => null])->assertCreated();
});

it('tells the basket what the delivery rules are', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules(['areas' => [['name' => 'Akure town', 'fee' => 100_000]]]))->assertOk();
    $product = $site->products()->create(['name' => 'Chair', 'slug' => 'chair', 'price' => 1_000_000, 'track_stock' => false]);

    $this->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $product->id, 'quantity' => 1])
        ->assertCreated()->assertJsonPath('data.delivery.areas.0.name', 'Akure town')->assertJsonPath('data.delivery.flat_fee', 150_000)->assertJsonPath('data.delivery.fee_pay', 'online');
});

it('sends a confirmed delivery order out, with a rider', function () {
    $site = sdShop();
    $id = sdCheckout($this, $site)->assertCreated()->json('data.id');

    $this->patchJson("/api/me/site/orders/{$id}", ['dispatch' => true])->assertUnprocessable()->assertJsonValidationErrors('status');

    $this->patchJson("/api/me/site/orders/{$id}", ['status' => 'confirmed'])->assertOk();
    $this->patchJson("/api/me/site/orders/{$id}", ['dispatch' => true, 'rider_name' => 'Tunde', 'rider_phone' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('rider_phone');

    $sent = $this->patchJson("/api/me/site/orders/{$id}", ['dispatch' => true, 'rider_name' => 'Tunde', 'rider_phone' => '0803 123 4567'])->assertOk()->json('data');
    expect($sent['rider_name'])->toBe('Tunde')->and($sent['dispatched_at'])->not->toBeNull()->and($sent['status'])->toBe('confirmed');

    $first = SiteOrder::find($id)->dispatched_at;
    $this->patchJson("/api/me/site/orders/{$id}", ['dispatch' => true, 'rider_name' => 'Bola'])->assertOk()->assertJsonPath('data.rider_name', 'Bola');
    expect(SiteOrder::find($id)->dispatched_at->equalTo($first))->toBeTrue();

    $this->patchJson("/api/me/site/orders/{$id}", ['status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');
});

it('does not send a pickup order out', function () {
    $site = sdShop();
    $id = sdCheckout($this, $site, ['delivery_method' => 'pickup', 'address' => null])->assertCreated()->json('data.id');
    $this->patchJson("/api/me/site/orders/{$id}", ['status' => 'confirmed'])->assertOk();

    $this->patchJson("/api/me/site/orders/{$id}", ['dispatch' => true])->assertUnprocessable();
});

it('lets the customer see the rider on their order page', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules())->assertOk();
    $order = sdCheckout($this, $site)->assertCreated()->json('data');
    $this->patchJson("/api/me/site/orders/{$order['id']}", ['status' => 'confirmed'])->assertOk();
    $this->patchJson("/api/me/site/orders/{$order['id']}", ['dispatch' => true, 'rider_name' => 'Tunde', 'rider_phone' => '08031234567'])->assertOk();

    $this->getJson("/api/sites/{$site->name}/orders/{$order['code']}?phone=08031234567")
        ->assertOk()->assertJsonPath('data.rider_name', 'Tunde')->assertJsonPath('data.delivery_fee', 150_000)->assertJsonPath('data.total', 1_150_000);
});

it('needs the delivery fee paid too, and gives it all to the business', function () {
    $site = sdShop();
    $this->putJson('/api/me/site/delivery', sdRules())->assertOk();
    $order = SiteOrder::find(sdCheckout($this, $site)->assertCreated()->json('data.id'));

    expect($order->markPaid(1_000_000))->toBeNull()
        ->and($order->fresh()->payment_status)->not->toBe(SiteOrder::PAID);

    expect($order->markPaid(1_150_000))->toBe(SiteOrder::PAID);
    $order = $order->fresh();
    // Rezlify's fee is on the goods only; the delivery fee reaches the business in full (no payment charge was passed in).
    expect($order->owner_amount)->toBe($order->subtotal - $order->rezlify_fee + 150_000);
});
