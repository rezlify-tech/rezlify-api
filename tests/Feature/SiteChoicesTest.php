<?php

use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function scShop(): Site
{
    config(['services.paystack.secret_key' => null]);

    $user = User::factory()->create();
    $site = new Site(['template_key' => 'anchor', 'mode' => 'light', 'title' => 'Mama Put', 'name' => 'sc'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Mama Put']])->save();
    Sanctum::actingAs($user);

    return $site;
}

/** A ₦3,000 rice plate with a required Protein and optional Extras, saved the way the owner's editor saves it. */
function scPlate(Site $site, $test): SiteProduct
{
    $plate = $site->products()->create(['name' => 'Jollof rice', 'slug' => 'jollof-'.random_int(100, 999), 'price' => 300_000, 'track_stock' => false]);

    $test->putJson("/api/me/site/products/{$plate->id}/choices", ['groups' => [
        ['name' => 'Protein', 'required' => true, 'choices' => [
            ['name' => 'Chicken', 'price_delta_naira' => 1200],
            ['name' => 'Beef', 'price_delta_naira' => 1500],
            ['name' => 'Fish', 'price_delta_naira' => 2000],
        ]],
        ['name' => 'Extras', 'multiple' => true, 'max_picks' => 2, 'choices' => [
            ['name' => 'Plantain', 'price_delta_naira' => 500],
            ['name' => 'Coleslaw', 'price_delta_naira' => 300],
            ['name' => 'Egg', 'price_delta_naira' => 200],
        ]],
    ]])->assertOk();

    return $plate->fresh();
}

function scIds(SiteProduct $plate): array
{
    return $plate->choiceGroups()->with('choices')->get()->flatMap->choices->pluck('id', 'name')->all();
}

function scAdd($test, Site $site, SiteProduct $plate, array $names, array $extra = [], ?string $token = null)
{
    $ids = scIds($plate);
    $request = $token ? $test->withHeader('X-Basket-Token', $token) : $test;

    return $request->postJson("/api/sites/{$site->name}/basket/items", $extra + ['product_id' => $plate->id, 'quantity' => 1, 'choices' => array_map(fn ($n) => $ids[$n], $names)]);
}

it('saves an item\'s choices and shows them with their price changes', function () {
    $site = scShop();
    $plate = scPlate($site, $this);

    $this->getJson("/api/sites/{$site->name}/products/{$plate->slug}")->assertOk()
        ->assertJsonPath('data.choice_groups.0.name', 'Protein')
        ->assertJsonPath('data.choice_groups.0.required', true)
        ->assertJsonPath('data.choice_groups.0.max', 1)
        ->assertJsonPath('data.choice_groups.0.choices.1.price_delta', 150_000)
        ->assertJsonPath('data.choice_groups.1.multiple', true)
        ->assertJsonPath('data.choice_groups.1.max', 2);
});

it('keeps the ids of choices that are saved again, and drops the ones removed', function () {
    $site = scShop();
    $plate = scPlate($site, $this);
    $beef = scIds($plate)['Beef'];
    $group = $plate->choiceGroups()->first();

    $this->putJson("/api/me/site/products/{$plate->id}/choices", ['groups' => [
        ['id' => $group->id, 'name' => 'Protein', 'required' => true, 'choices' => [
            ['id' => $beef, 'name' => 'Beef', 'price_delta_naira' => 1800, 'is_available' => false],
        ]],
    ]])->assertOk();

    $plate = $plate->fresh();
    expect($plate->choiceGroups()->count())->toBe(1)
        ->and($plate->choiceGroups()->first()->choices()->count())->toBe(1)
        ->and(scIds($plate)['Beef'])->toBe($beef)
        ->and($plate->choiceGroups()->first()->choices()->first()->price_delta)->toBe(180_000)
        ->and($plate->choiceGroups()->first()->choices()->first()->is_available)->toBeFalse();
});

it('adds the price of each pick to the item and shows it in the basket', function () {
    $site = scShop();
    $plate = scPlate($site, $this);

    $res = scAdd($this, $site, $plate, ['Beef', 'Plantain', 'Egg'], ['quantity' => 2, 'note' => 'No pepper please'])->assertCreated();

    // ₦3,000 + ₦1,500 + ₦500 + ₦200 = ₦5,200 each, two of them.
    $line = $res->json('data.lines.0');
    expect($line['unit_price'])->toBe(520_000)->and($line['line_total'])->toBe(1_040_000)->and($line['note'])->toBe('No pepper please');
    expect(collect($line['choices'])->pluck('name')->all())->toEqualCanonicalizing(['Beef', 'Plantain', 'Egg']);
    expect($res->json('data.subtotal'))->toBe(1_040_000);
});

it('makes the customer choose what is required and keeps to the limits', function () {
    $site = scShop();
    $plate = scPlate($site, $this);

    scAdd($this, $site, $plate, [])->assertUnprocessable()->assertJsonValidationErrors('quantity');
    scAdd($this, $site, $plate, ['Beef', 'Fish'])->assertUnprocessable();
    scAdd($this, $site, $plate, ['Beef', 'Plantain', 'Coleslaw', 'Egg'])->assertUnprocessable();
    scAdd($this, $site, $plate, ['Beef', 'Plantain', 'Coleslaw'])->assertCreated();
});

it('refuses a choice that is sold out today or does not belong to the item', function () {
    $site = scShop();
    $plate = scPlate($site, $this);
    $other = $site->products()->create(['name' => 'Suya', 'slug' => 'suya', 'price' => 200_000, 'track_stock' => false]);
    $this->putJson("/api/me/site/products/{$other->id}/choices", ['groups' => [['name' => 'Size', 'required' => true, 'choices' => [['name' => 'Big']]]]])->assertOk();

    $fish = scIds($plate)['Fish'];
    $plate->choiceGroups()->first()->choices()->whereKey($fish)->update(['is_available' => false]);

    scAdd($this, $site, $plate, ['Fish'])->assertUnprocessable();
    $this->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $plate->id, 'quantity' => 1, 'choices' => [scIds($other)['Big']]])->assertUnprocessable();
});

it('says an item is out when nothing is left to pick for a required question', function () {
    $site = scShop();
    $plate = scPlate($site, $this);
    $this->getJson("/api/sites/{$site->name}/products/{$plate->slug}")->assertJsonPath('data.in_stock', true);

    $plate->choiceGroups()->first()->choices()->update(['is_available' => false]);

    $this->getJson("/api/sites/{$site->name}/products/{$plate->slug}")->assertJsonPath('data.in_stock', false);
});

it('puts the same picks on one line and different picks or notes on separate lines', function () {
    $site = scShop();
    $plate = scPlate($site, $this);

    $token = scAdd($this, $site, $plate, ['Beef', 'Egg'])->assertCreated()->json('token');
    scAdd($this, $site, $plate, ['Egg', 'Beef'], [], $token)->assertCreated();
    expect(scAdd($this, $site, $plate, ['Beef', 'Egg'], [], $token)->json('data.lines'))->toHaveCount(1);

    $lines = scAdd($this, $site, $plate, ['Chicken'], [], $token)->json('data.lines');
    expect($lines)->toHaveCount(2)->and($lines[0]['quantity'])->toEqual(3);

    expect(scAdd($this, $site, $plate, ['Beef', 'Egg'], ['note' => 'Extra spicy'], $token)->json('data.lines'))->toHaveCount(3);
});

it('copies the picks and price into the order, and a later price change does not touch it', function () {
    $site = scShop();
    $plate = scPlate($site, $this);

    $token = scAdd($this, $site, $plate, ['Chicken', 'Coleslaw'], ['note' => 'Less rice'])->assertCreated()->json('token');
    $order = $this->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/checkout", [
        'customer_name' => 'Ada', 'phone' => '08031234567', 'delivery_method' => 'pickup',
    ])->assertCreated();

    // ₦3,000 + ₦1,200 + ₦300.
    $order->assertJsonPath('data.subtotal', 450_000)->assertJsonPath('data.items.0.unit_price', 450_000)->assertJsonPath('data.items.0.note', 'Less rice');
    expect(collect($order->json('data.items.0.choices'))->pluck('name')->all())->toEqualCanonicalizing(['Chicken', 'Coleslaw']);

    $plate->choiceGroups()->first()->choices()->where('name', 'Chicken')->update(['price_delta' => 900_000]);

    $this->getJson('/api/me/site/orders')->assertOk()->assertJsonPath('data.0.items.0.unit_price', 450_000);
});

it('refuses to place an order when a pick was sold out after it went in the basket', function () {
    $site = scShop();
    $plate = scPlate($site, $this);

    $token = scAdd($this, $site, $plate, ['Beef'])->assertCreated()->json('token');
    $plate->choiceGroups()->first()->choices()->where('name', 'Beef')->update(['is_available' => false]);

    $this->withHeader('X-Basket-Token', $token)->getJson("/api/sites/{$site->name}/basket")->assertJsonPath('data.lines.0.in_stock', false);
    $this->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/checkout", [
        'customer_name' => 'Ada', 'phone' => '08031234567', 'delivery_method' => 'pickup',
    ])->assertUnprocessable()->assertJsonValidationErrors('basket');
});

it('lets a price change be negative, and never goes below zero', function () {
    $site = scShop();
    $item = $site->products()->create(['name' => 'Small chops', 'slug' => 'chops', 'price' => 100_000, 'track_stock' => false]);
    $this->putJson("/api/me/site/products/{$item->id}/choices", ['groups' => [['name' => 'Pack', 'required' => true, 'choices' => [
        ['name' => 'Half', 'price_delta_naira' => -300], ['name' => 'Free', 'price_delta_naira' => -5000],
    ]]]])->assertOk();

    $ids = scIds($item);
    $token = $this->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $item->id, 'quantity' => 1, 'choices' => [$ids['Half']]])->assertCreated()->assertJsonPath('data.lines.0.unit_price', 70_000)->json('token');
    $this->withHeader('X-Basket-Token', $token)->postJson("/api/sites/{$site->name}/basket/items", ['product_id' => $item->id, 'quantity' => 1, 'choices' => [$ids['Free']]])->assertCreated()->assertJsonPath('data.lines.1.unit_price', 0);
});

it('refuses choices that make no sense when the owner saves them', function () {
    $site = scShop();
    $plate = scPlate($site, $this);
    $url = "/api/me/site/products/{$plate->id}/choices";

    $this->putJson($url, ['groups' => [['name' => 'Protein', 'choices' => []]]])->assertUnprocessable();
    $this->putJson($url, ['groups' => [['name' => '', 'choices' => [['name' => 'A']]]]])->assertUnprocessable();
    $this->putJson($url, ['groups' => [['name' => 'Extras', 'multiple' => true, 'min_picks' => 3, 'max_picks' => 2, 'choices' => [['name' => 'A']]]]])->assertUnprocessable();
    $this->putJson($url, ['groups' => array_fill(0, 9, ['name' => 'G', 'choices' => [['name' => 'A']]])])->assertUnprocessable();
    $this->putJson($url, ['groups' => []])->assertOk();
    expect($plate->fresh()->choiceGroups()->count())->toBe(0);
});
