<?php

use App\Models\Site;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function skShop(): Site
{
    config(['services.paystack.secret_key' => null]);

    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hush', 'mode' => 'light', 'title' => 'Kaito', 'name' => 'sk'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Kaito']])->save();
    Sanctum::actingAs($user);

    return $site;
}

/** One ₦10,000 item in a basket, then checkout for pickup. */
function skCheckout($test, Site $site)
{
    $product = $site->products()->firstOrCreate(['slug' => 'jollof'], ['name' => 'Jollof', 'price' => 1_000_000, 'track_stock' => false]);
    $token = $test->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $product->id, 'quantity' => 1])->assertCreated()->json('token');

    return $test->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/checkout", ['customer_name' => 'Ada', 'phone' => '08031234567', 'delivery_method' => 'pickup']);
}

function skDays(array $open, string $from = '09:00', string $to = '21:00'): array
{
    $days = [];
    foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $d) {
        $days[$d] = ['open' => in_array($d, $open, true), 'from' => $from, 'to' => $to];
    }

    return $days;
}

function skSave($test, array $over = [])
{
    return $test->putJson('/api/me/site/kitchen', $over + ['hours_on' => false, 'days' => skDays([]), 'paused' => false, 'paused_message' => '', 'minimum_naira' => null]);
}

function skAt(string $when): void
{
    Carbon::setTestNow(Carbon::parse($when, 'Africa/Lagos'));
}

afterEach(fn () => Carbon::setTestNow());

it('takes orders as before when nothing is set', function () {
    $site = skShop();

    $this->getJson('/api/me/site/kitchen')->assertOk()->assertJsonPath('data.hours_on', false)->assertJsonPath('data.status.open', true)->assertJsonPath('data.minimum', null);
    skCheckout($this, $site)->assertCreated();
});

it('saves hours, a minimum and the pause message, and reads them back', function () {
    skShop();

    skSave($this, ['hours_on' => true, 'days' => skDays(['mon', 'fri']), 'minimum_naira' => 3000, 'paused_message' => 'Back at 6pm'])->assertOk()
        ->assertJsonPath('data.minimum', 300_000)->assertJsonPath('data.days.fri.open', true)->assertJsonPath('data.days.sat.open', false)->assertJsonPath('data.paused_message', 'Back at 6pm');

    $this->getJson('/api/me/site/kitchen')->assertOk()->assertJsonPath('data.hours_on', true)->assertJsonPath('data.minimum', 300_000);
});

it('refuses hours with no open day and a time that is not a time', function () {
    skShop();

    skSave($this, ['hours_on' => true, 'days' => skDays([])])->assertUnprocessable()->assertJsonValidationErrors('days');
    skSave($this, ['hours_on' => true, 'days' => ['fri' => ['open' => true, 'from' => '9am', 'to' => '21:00']]])->assertUnprocessable();
    skSave($this, ['hours_on' => false, 'days' => skDays([])])->assertOk();
});

it('takes the order inside opening hours', function () {
    $site = skShop();
    skSave($this, ['hours_on' => true, 'days' => skDays(['fri'])])->assertOk();

    skAt('2026-12-11 12:00');
    skCheckout($this, $site)->assertCreated();
});

it('turns the order away outside hours, and says when it opens', function () {
    $site = skShop();
    skSave($this, ['hours_on' => true, 'days' => skDays(['fri', 'sat'])])->assertOk();

    skAt('2026-12-11 22:30');
    $this->getJson("/api/sites/{$site->name}/basket")->assertOk()->assertJsonPath('data.kitchen.open', false)->assertJsonPath('data.kitchen.reason', 'hours')->assertJsonPath('data.kitchen.opens', 'tomorrow at 9:00am');
    skCheckout($this, $site)->assertUnprocessable()->assertJsonValidationErrors('basket');
    expect($site->orders()->count())->toBe(0);

    skAt('2026-12-11 07:00');
    $this->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.kitchen.opens', 'today at 9:00am');

    skAt('2026-12-12 23:00');
    $this->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.kitchen.opens', 'on Friday at 9:00am');
});

it('keeps a window that runs past midnight open until it ends', function () {
    $site = skShop();
    skSave($this, ['hours_on' => true, 'days' => skDays(['fri'], '18:00', '02:00')])->assertOk();

    skAt('2026-12-11 19:00');
    $this->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.kitchen.open', true);
    skAt('2026-12-12 01:00');
    $this->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.kitchen.open', true);
    skAt('2026-12-12 03:00');
    $this->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.kitchen.open', false);
});

it('pauses and restarts orders in one tap, whatever the hours say', function () {
    $site = skShop();

    $this->postJson('/api/me/site/kitchen/pause', ['paused' => true, 'message' => 'Out of gas, back tomorrow'])->assertOk()->assertJsonPath('data.status.open', false)->assertJsonPath('data.status.reason', 'paused');
    skCheckout($this, $site)->assertUnprocessable();
    $this->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.kitchen.message', 'Out of gas, back tomorrow');

    $this->postJson('/api/me/site/kitchen/pause', ['paused' => false])->assertOk()->assertJsonPath('data.status.open', true)->assertJsonPath('data.paused_message', 'Out of gas, back tomorrow');
    skCheckout($this, $site)->assertCreated();
});

it('holds a basket under the minimum order and says how much more to add', function () {
    $site = skShop();
    skSave($this, ['minimum_naira' => 15000])->assertOk();

    $response = skCheckout($this, $site)->assertUnprocessable()->assertJsonValidationErrors('basket');
    expect($response->json('errors.basket.0'))->toContain('minimum order is ₦15,000')->toContain('Add ₦5,000 more');

    skSave($this, ['minimum_naira' => 10000])->assertOk();
    skCheckout($this, $site)->assertCreated();
});
