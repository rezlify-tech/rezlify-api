<?php

use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function plSite(User $user, string $title = 'Ada Fashion'): Site
{
    $site = new Site(['template_key' => 'mall', 'mode' => 'light', 'title' => $title]);
    $site->user_id = $user->id;
    $site->save();

    return $site;
}

it('keeps one list of website products and products that are on no website', function () {
    Sanctum::actingAs($user = User::factory()->create());
    $site = plSite($user);
    $site->products()->create(['name' => 'Ankara gown', 'slug' => 'ankara-gown', 'price' => 1850000]);

    $this->postJson('/api/me/products', ['name' => 'Sewing machine', 'price_naira' => 65000])->assertCreated();

    $new = SiteProduct::query()->where('name', 'Sewing machine')->sole();
    expect($new->sites()->count())->toBe(0)
        ->and($new->user_id)->toBe($user->id)
        ->and(SiteProduct::query()->where('name', 'Ankara gown')->sole()->user_id)->toBe($user->id)
        // Not on the website until the owner adds it.
        ->and($site->products()->count())->toBe(1);

    $list = $this->getJson('/api/me/products')->assertOk()->assertJsonPath('meta.total', 2);
    expect(collect($list->json('data'))->firstWhere('name', 'Ankara gown')['websites'])->toBe(['Ada Fashion'])
        ->and(collect($list->json('data'))->firstWhere('name', 'Sewing machine')['websites'])->toBe([]);

    $this->getJson('/api/me/products?show=website')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/me/products?q=sewing')->assertJsonPath('meta.total', 1);
});

it('changes and removes a product from the list, only the owner\'s own', function () {
    Sanctum::actingAs($user = User::factory()->create());
    $id = $this->postJson('/api/me/products', ['name' => 'Fan', 'price_naira' => 22000])->assertCreated()->json('data.id');

    $this->patchJson("/api/me/products/{$id}", ['price_naira' => 20000, 'track_stock' => true, 'stock' => 0])->assertOk();
    $this->getJson('/api/me/products?show=sold_out')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.price', 2000000);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/me/products')->assertJsonPath('meta.total', 0);
    $this->patchJson("/api/me/products/{$id}", ['name' => 'Mine now'])->assertNotFound();
    $this->deleteJson("/api/me/products/{$id}")->assertNotFound();

    Sanctum::actingAs($user);
    $this->deleteJson("/api/me/products/{$id}")->assertOk();
    expect(SiteProduct::query()->count())->toBe(0);
});

it('keeps the products and their pictures when a website is deleted', function () {
    Storage::fake(\App\Support\ImageStore::disk());
    Sanctum::actingAs($user = User::factory()->create());
    $site = plSite($user);
    $product = $site->products()->create(['name' => 'Scarf', 'slug' => 'scarf', 'price' => 350000]);
    $this->post("/api/me/site/products/{$product->id}/photos", ['photos' => [UploadedFile::fake()->image('a.jpg', 600, 600)]], ['Accept' => 'application/json', 'X-Site' => $site->id])->assertCreated();
    $disk = Storage::disk(\App\Support\ImageStore::disk());
    $disk->put("sites/{$site->id}/logo.png", 'x');

    $this->deleteJson("/api/me/sites/{$site->id}")->assertOk();

    $kept = SiteProduct::query()->sole();
    expect($kept->sites()->count())->toBe(0);
    $disk->assertExists($kept->photos[0]);
    $disk->assertMissing("sites/{$site->id}/logo.png");
    $this->getJson('/api/me/products')->assertJsonPath('meta.total', 1);
});

it('shows the owner\'s marketplace ads in the same list, but not to a team member', function () {
    Sanctum::actingAs($user = User::factory()->create());
    $category = \App\Models\Category::query()->forceCreate(['name' => 'Home', 'slug' => 'pl-home']);
    $state = \App\Models\State::query()->forceCreate(['name' => 'Ondo', 'slug' => 'pl-ondo']);
    $city = \App\Models\City::query()->forceCreate(['state_id' => $state->id, 'name' => 'Akure', 'slug' => 'pl-akure']);
    $ad = (new \App\Models\Listing)->forceFill([
        'user_id' => $user->id, 'category_id' => $category->id, 'state_id' => $state->id, 'city_id' => $city->id, 'title' => 'Standing fan', 'slug' => 'standing-fan',
        'description' => 'A fan in good working order.', 'price' => 2200000, 'condition' => 'nigerian_used', 'status' => 'active',
    ]);
    $ad->save();
    $this->postJson('/api/me/products', ['name' => 'Scarf', 'price_naira' => 3500])->assertCreated();

    $list = $this->getJson('/api/me/products')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('counts.all', 2);
    $row = collect($list->json('data'))->firstWhere('kind', 'ad');
    expect($row['id'])->toBe($ad->id)->and($row['market'])->toBe($ad->status->value);
    $this->getJson('/api/me/products?show=market')->assertJsonPath('meta.total', 1);

    $helper = User::factory()->create();
    \App\Models\TeamMember::query()->forceCreate(['owner_id' => $user->id, 'user_id' => $helper->id, 'email' => $helper->email, 'role' => 'editor', 'accepted_at' => now()]);
    Sanctum::actingAs($helper);
    $this->getJson('/api/me/products', ['X-Team' => $user->id])->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Scarf');
});

it('puts one product on two websites, and takes it off one without losing it', function () {
    Sanctum::actingAs($user = User::factory()->create());
    $first = plSite($user);
    $second = plSite($user, 'Ada Kids');
    $gown = $first->products()->create(['name' => 'Gown', 'slug' => 'gown', 'price' => 1000000, 'track_stock' => true, 'stock' => 5]);
    $second->products()->create(['name' => 'Other gown', 'slug' => 'gown', 'price' => 500000]);
    $here = ['X-Site' => $second->id];

    $this->getJson('/api/me/site/products/mine', $here)->assertOk()->assertJsonPath('meta.total', 2);
    $this->postJson('/api/me/site/products/add', ['ids' => [$gown->id]], $here)->assertOk()->assertJsonPath('added', 1);
    // Adding it again changes nothing.
    $this->postJson('/api/me/site/products/add', ['ids' => [$gown->id]], $here)->assertJsonPath('added', 0);

    expect($second->products()->count())->toBe(2)
        ->and($gown->fresh()->slug)->toBe('gown-2')
        ->and($gown->sites()->count())->toBe(2);
    $this->getJson('/api/me/site/products', $here)->assertJsonPath('meta.total', 2)->assertJsonPath('data.1.id', $gown->id);

    $this->postJson("/api/me/site/products/{$gown->id}/remove", [], $here)->assertOk();
    expect($second->products()->count())->toBe(1)->and($first->products()->count())->toBe(1);

    $this->postJson('/api/me/site/products/bulk', ['ids' => [$gown->id], 'action' => 'remove'], ['X-Site' => $first->id])->assertOk();
    expect($first->products()->count())->toBe(0)->and($gown->fresh())->not->toBeNull();
});

it('does not put someone else\'s product on a website', function () {
    Sanctum::actingAs(User::factory()->create());
    $theirs = $this->postJson('/api/me/products', ['name' => 'Fan', 'price_naira' => 22000])->json('data.id');

    Sanctum::actingAs($user = User::factory()->create());
    $site = plSite($user);
    $this->postJson('/api/me/site/products/add', ['ids' => [$theirs]], ['X-Site' => $site->id])->assertJsonPath('added', 0);
    expect($site->products()->count())->toBe(0);
});
