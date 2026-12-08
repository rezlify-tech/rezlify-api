<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteOrder;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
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

function fillBasket($test): array
{
    $token = $test->postJson('/api/sites/tundefashion/basket/items', [
        'product_id' => $test->shirt->id, 'variant_id' => $test->medium->id, 'quantity' => 2,
    ])->assertCreated()->json('token');
    $test->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $test->rice->id, 'quantity' => 2.5], ['X-Basket-Token' => $token])->assertCreated();

    return ['X-Basket-Token' => $token];
}

function customer(array $over = []): array
{
    return $over + ['customer_name' => 'Ada Obi', 'phone' => '0803 123 4567', 'delivery_method' => 'pickup'];
}

it('turns the basket into an order at today’s prices, takes stock off and empties the basket', function () {
    $headers = fillBasket($this);

    $response = $this->postJson('/api/sites/tundefashion/checkout', customer(['email' => 'ada@example.com', 'note' => 'Wrap as a gift']), $headers)
        ->assertCreated()
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.payment_status', 'unpaid')
        ->assertJsonPath('data.subtotal', 3600000 + 625000)
        ->assertJsonCount(2, 'data.items')
        ->assertJsonPath('data.items.0.variant', 'M')
        ->assertJsonPath('data.items.1.quantity_label', '2.5 kg');

    expect($response->json('data.code'))->toMatch('/^[A-HJ-KM-NP-Z2-9]{6}$/')
        ->and($this->medium->fresh()->stock)->toBe(3.0)
        ->and($this->rice->fresh()->stock)->toBe(17.5);
    $this->getJson('/api/sites/tundefashion/basket', $headers)->assertJsonPath('data.count', 0);

    // Later price changes never touch an order already made.
    $this->shirt->update(['price' => 9900000]);
    $this->medium->update(['price' => 9900000]);
    expect(SiteOrder::first()->items()->first()->unit_price)->toBe(1800000);
});

it('needs a basket, a real Nigerian number and an address for delivery', function () {
    $this->postJson('/api/sites/tundefashion/checkout', customer())->assertJsonValidationErrors('basket');

    $headers = fillBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', customer(['phone' => '12345']), $headers)->assertJsonValidationErrors('phone');
    $this->postJson('/api/sites/tundefashion/checkout', customer(['delivery_method' => 'delivery']), $headers)->assertJsonValidationErrors('address');
    $this->postJson('/api/sites/tundefashion/checkout', customer(['delivery_method' => 'courier']), $headers)->assertJsonValidationErrors('delivery_method');
    expect(SiteOrder::count())->toBe(0);

    $this->postJson('/api/sites/tundefashion/checkout', customer(['delivery_method' => 'delivery', 'address' => '12 Ondo Road, Akure']), $headers)
        ->assertCreated();
    expect(SiteOrder::first()->phone)->toBe('+2348031234567')->and(SiteOrder::first()->address)->toBe('12 Ondo Road, Akure');
});

it('refuses the whole order, and changes nothing, when something sold out meanwhile', function () {
    $headers = fillBasket($this);
    $this->medium->update(['stock' => 1]);

    $this->postJson('/api/sites/tundefashion/checkout', customer(), $headers)->assertJsonValidationErrors('basket');

    expect(SiteOrder::count())->toBe(0)
        ->and($this->rice->fresh()->stock)->toBe(20.0)
        ->and($this->getJson('/api/sites/tundefashion/basket', $headers)->json('data.count'))->toBe(2);
});

it('lets the last item go to only one customer', function () {
    $this->medium->update(['stock' => 2]);
    $first = fillBasket($this);
    $second = $this->postJson('/api/sites/tundefashion/basket/items', ['product_id' => $this->shirt->id, 'variant_id' => $this->medium->id, 'quantity' => 2])
        ->assertCreated()->json('token');

    $this->postJson('/api/sites/tundefashion/checkout', customer(), $first)->assertCreated();
    $this->postJson('/api/sites/tundefashion/checkout', customer(), ['X-Basket-Token' => $second])->assertJsonValidationErrors('basket');
});

it('quietly ignores bots', function () {
    $headers = fillBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', customer(['website' => 'http://spam.example']), $headers)->assertCreated();

    expect(SiteOrder::count())->toBe(0);
});

it('stops one sender placing too many orders in a day', function () {
    foreach (range(1, 10) as $i) {
        $order = new SiteOrder(['customer_name' => 'A', 'phone' => '+2348031234567', 'delivery_method' => 'pickup']);
        $order->site_id = $this->site->id;
        $order->code = 'AAAA'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $order->subtotal = 1;
        $order->ip_hash = hash('sha256', '127.0.0.1|'.config('app.key'));
        $order->save();
    }
    $headers = fillBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', customer(), $headers)->assertStatus(429);
});

it('lets a customer check an order only with the code and their own number', function () {
    $headers = fillBasket($this);
    $code = $this->postJson('/api/sites/tundefashion/checkout', customer(), $headers)->json('data.code');

    $this->getJson("/api/sites/tundefashion/orders/$code?phone=08031234567")->assertOk()->assertJsonPath('data.code', $code)->assertJsonMissingPath('data.phone');
    $this->getJson("/api/sites/tundefashion/orders/$code?phone=08099999999")->assertNotFound();
    $this->getJson("/api/sites/tundefashion/orders/$code")->assertNotFound();
});

it('shows the owner their orders, moves them on, and puts stock back when one is cancelled', function () {
    $headers = fillBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', customer(), $headers)->assertCreated();
    $order = SiteOrder::first();

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/orders')->assertOk()->assertJsonPath('data.0.customer_name', 'Ada Obi')->assertJsonPath('data.0.phone', '+2348031234567')->assertJsonPath('counts.new', 1);
    $this->getJson('/api/me/site/orders?status=completed')->assertJsonCount(0, 'data');

    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'completed'])->assertJsonValidationErrors('status');
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'confirmed'])->assertOk()->assertJsonPath('data.status', 'confirmed');
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'cancelled'])->assertOk();

    expect($this->medium->fresh()->stock)->toBe(5.0)->and($this->rice->fresh()->stock)->toBe(20.0);
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'confirmed'])->assertJsonValidationErrors('status');
});

it('keeps the order readable after a product is deleted, and keeps owners apart', function () {
    $headers = fillBasket($this);
    $this->postJson('/api/sites/tundefashion/checkout', customer(), $headers)->assertCreated();
    $order = SiteOrder::first();

    $this->rice->delete();
    expect($order->fresh('items')->items->pluck('name')->all())->toBe(['Ankara shirt', 'Rice']);

    $state = State::first();
    $other = new Shop([
        'name' => 'Other', 'description' => 'x', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Road',
    ]);
    $other->user_id = User::factory()->create()->id;
    $other->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $other->site()->create(['template_key' => 'fresh', 'mode' => 'light', 'title' => 'Other', 'name' => 'othershop']);
    Sanctum::actingAs($other->user->fresh());

    $this->getJson("/api/me/site/orders/{$order->id}")->assertNotFound();
    $this->patchJson("/api/me/site/orders/{$order->id}", ['status' => 'confirmed'])->assertNotFound();
    expect($this->getJson('/api/me/site/orders')->json('data'))->toBe([]);
});

it('emails the owner about a new order, and the customer when they left an email', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $headers = fillBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', customer(['email' => 'ada@example.com']), $headers)->assertCreated();

    \Illuminate\Support\Facades\Notification::assertSentTo($this->owner, \App\Notifications\RezlifyEmail::class, fn ($email) => $email->kind === 'site_order_owner' && str_contains($email->subject, 'New order'));
    \Illuminate\Support\Facades\Notification::assertSentOnDemand(\App\Notifications\RezlifyEmail::class, fn ($email, $channels, $notifiable) => $email->kind === 'site_order_customer' && $notifiable->routes['mail'] === 'ada@example.com');
});

it('tells only the owner when the customer left no email', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $headers = fillBasket($this);

    $this->postJson('/api/sites/tundefashion/checkout', customer(), $headers)->assertCreated();

    \Illuminate\Support\Facades\Notification::assertSentTo($this->owner, \App\Notifications\RezlifyEmail::class);
    \Illuminate\Support\Facades\Notification::assertSentOnDemandTimes(\App\Notifications\RezlifyEmail::class, 0);
});
