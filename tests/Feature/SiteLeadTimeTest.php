<?php

use App\Models\Site;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function ltShop(): Site
{
    config(['services.paystack.secret_key' => null]);

    $user = User::factory()->create();
    $site = new Site(['template_key' => 'bakery', 'mode' => 'light', 'title' => 'Sweet Tolu', 'name' => 'lt'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Sweet Tolu']])->save();
    Sanctum::actingAs($user);

    return $site;
}

/** A custom cake needing 2 days notice, and a pie needing none. */
function ltProducts(Site $site): array
{
    $cake = $site->products()->create(['name' => 'Birthday cake', 'slug' => 'cake', 'price' => 2_500_000, 'track_stock' => false, 'lead_days' => 2, 'note_label' => 'Message on the cake']);
    $pie = $site->products()->create(['name' => 'Meat pie', 'slug' => 'pie', 'price' => 150_000, 'track_stock' => false]);

    return [$cake, $pie];
}

function ltCheckout($test, Site $site, $product, array $extra = [])
{
    $token = $test->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $product->id, 'quantity' => 1])->assertCreated()->json('token');

    return $test->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/checkout", $extra + ['customer_name' => 'Ada', 'phone' => '08031234567', 'delivery_method' => 'pickup']);
}

afterEach(fn () => Carbon::setTestNow());

it('lets the owner set the notice and the note label on an item', function () {
    ltShop();

    $id = $this->postJson('/api/me/site/products', ['name' => 'Wedding cake', 'price_naira' => 80000, 'lead_days' => 5, 'note_label' => 'Message on the cake'])->assertCreated()
        ->assertJsonPath('data.lead_days', 5)->assertJsonPath('data.note_label', 'Message on the cake')->json('data.id');

    $this->patchJson("/api/me/site/products/{$id}", ['lead_days' => 0, 'note_label' => ''])->assertOk()->assertJsonPath('data.lead_days', 0)->assertJsonPath('data.note_label', null);
    $this->postJson('/api/me/site/products', ['name' => 'X', 'price_naira' => 100, 'lead_days' => 99])->assertUnprocessable()->assertJsonValidationErrors('lead_days');
});

it('needs a date for an item that needs notice', function () {
    $site = ltShop();
    [$cake] = ltProducts($site);

    ltCheckout($this, $site, $cake)->assertUnprocessable()->assertJsonValidationErrors('needed_on');
    expect($site->orders()->count())->toBe(0);
});

it('refuses a date inside the notice and names the earliest day', function () {
    $site = ltShop();
    [$cake] = ltProducts($site);
    Carbon::setTestNow(Carbon::parse('2026-12-11 10:00', 'Africa/Lagos'));

    $response = ltCheckout($this, $site, $cake, ['needed_on' => '2026-12-12'])->assertUnprocessable()->assertJsonValidationErrors('needed_on');
    expect($response->json('errors.needed_on.0'))->toContain('Birthday cake needs 2 days notice')->toContain('Sun 13 Dec');
});

it('takes a date far enough ahead and keeps it on the order', function () {
    $site = ltShop();
    [$cake] = ltProducts($site);
    Carbon::setTestNow(Carbon::parse('2026-12-11 10:00', 'Africa/Lagos'));

    $order = ltCheckout($this, $site, $cake, ['needed_on' => '2026-12-13'])->assertCreated()->json('data');
    expect($order['needed_on'])->toBe('2026-12-13');
    expect($site->orders()->first()->needed_on->toDateString())->toBe('2026-12-13');
});

it('asks for no date when nothing needs notice, but still takes one', function () {
    $site = ltShop();
    [, $pie] = ltProducts($site);
    Carbon::setTestNow(Carbon::parse('2026-12-11 10:00', 'Africa/Lagos'));

    ltCheckout($this, $site, $pie)->assertCreated()->assertJsonPath('data.needed_on', null);
    ltCheckout($this, $site, $pie, ['needed_on' => '2026-12-14'])->assertCreated()->assertJsonPath('data.needed_on', '2026-12-14');
    ltCheckout($this, $site, $pie, ['needed_on' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors('needed_on');
    ltCheckout($this, $site, $pie, ['needed_on' => 'tomorrow'])->assertUnprocessable()->assertJsonValidationErrors('needed_on');
});

it('shows the longest notice and the earliest date in the basket', function () {
    $site = ltShop();
    [$cake, $pie] = ltProducts($site);
    Carbon::setTestNow(Carbon::parse('2026-12-11 10:00', 'Africa/Lagos'));

    $token = $this->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $pie->id, 'quantity' => 1])->json('token');
    $this->withHeader('X-Basket-Token', $token)->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.lead_days', 0)->assertJsonPath('data.earliest_on', null);

    $this->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $cake->id, 'quantity' => 1])->assertCreated();
    $this->withHeader('X-Basket-Token', $token)->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.lead_days', 2)->assertJsonPath('data.earliest_on', '2026-12-13')->assertJsonPath('data.lines.1.note_label', 'Message on the cake');
});
