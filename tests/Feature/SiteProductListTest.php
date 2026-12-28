<?php

use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function plShop(int $count = 0): array
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'zuri'.random_int(100, 999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
        $ids[] = plProduct($site, "Item {$i}", $i % 2 ? 'Shoes' : 'Bags', $i * 1000)->id;
    }

    return [$site, $ids];
}

function plProduct(Site $site, string $name, ?string $category, int $naira, array $extra = []): SiteProduct
{
    $product = new SiteProduct(['name' => $name, 'category' => $category, 'price' => $naira * 100, 'unit' => 'piece', 'min_quantity' => 1, 'quantity_step' => 1, 'track_stock' => false, 'is_visible' => true, ...$extra]);
    $product->slug = \Illuminate\Support\Str::slug($name).'-'.random_int(1000, 9999);
    $product->position = (int) $site->products()->max(Site::PRODUCT_SORT) + 1;
    $product->user_id = $site->user_id;
    $product->save();
    $site->products()->attach($product->id, ['sort' => $product->position]);

    return $product;
}

it('lists products a page at a time with totals for the whole shop', function () {
    plShop(60);

    $this->getJson('/api/me/site/products')->assertOk()
        ->assertJsonCount(25, 'data')
        ->assertJsonPath('meta.total', 60)->assertJsonPath('meta.last_page', 3)
        ->assertJsonPath('counts.all', 60)->assertJsonPath('counts.visible', 60)
        ->assertJsonPath('categories.0.name', 'Bags')->assertJsonPath('categories.0.count', 30);

    $this->getJson('/api/me/site/products?page=3')->assertOk()->assertJsonCount(10, 'data');
    $this->getJson('/api/me/site/products?per_page=101')->assertUnprocessable();
});

it('searches by name or category, filters by category and status, and sorts', function () {
    [$site] = plShop();
    plProduct($site, 'Red heels', 'Shoes', 25000);
    plProduct($site, 'Blue tote', 'Bags', 12000);
    plProduct($site, 'Plain cap', null, 3000, ['is_visible' => false]);
    plProduct($site, 'Gone sandals', 'Shoes', 9000, ['track_stock' => true, 'stock' => 0]);

    $this->getJson('/api/me/site/products?q=HEELS')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Red heels');
    $this->getJson('/api/me/site/products?q=bags')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Blue tote');
    $this->getJson('/api/me/site/products?category=Shoes')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/me/site/products?category=-')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Plain cap');
    $this->getJson('/api/me/site/products?status=hidden')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/me/site/products?status=sold_out')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Gone sandals');
    $this->getJson('/api/me/site/products?sort=price_high')->assertOk()->assertJsonPath('data.0.name', 'Red heels');
    $this->getJson('/api/me/site/products?sort=name')->assertOk()->assertJsonPath('data.0.name', 'Blue tote');
    $this->getJson('/api/me/site/products')->assertOk()->assertJsonPath('counts.hidden', 1)->assertJsonPath('counts.sold_out', 1)->assertJsonPath('counts.no_category', 1);
});

it('finds products by id for a section that picked them', function () {
    [, $ids] = plShop(5);

    $this->getJson('/api/me/site/products?ids='.$ids[1].','.$ids[3])->assertOk()->assertJsonCount(2, 'data');
});

it('never shows another owner\'s products', function () {
    plShop(3);
    [$other] = plShop();
    plProduct($other, 'Mine only', 'Shoes', 5000);

    $this->getJson('/api/me/site/products')->assertOk()->assertJsonPath('meta.total', 1);
});

it('changes many products at once', function () {
    [$site, $ids] = plShop(6);
    $some = array_slice($ids, 0, 3);

    $this->postJson('/api/me/site/products/bulk', ['ids' => $some, 'action' => 'hide'])->assertOk()->assertJsonPath('changed', 3);
    expect($site->products()->where('is_visible', false)->count())->toBe(3);

    $this->postJson('/api/me/site/products/bulk', ['ids' => $some, 'action' => 'show'])->assertOk();
    expect($site->products()->where('is_visible', false)->count())->toBe(0);

    $this->postJson('/api/me/site/products/bulk', ['ids' => $some, 'action' => 'category', 'category' => ' Sale '])->assertOk();
    expect($site->products()->where('category', 'Sale')->count())->toBe(3);

    $this->postJson('/api/me/site/products/bulk', ['ids' => [$ids[5]], 'action' => 'top'])->assertOk();
    $this->getJson('/api/me/site/products')->assertJsonPath('data.0.id', $ids[5]);

    $this->postJson('/api/me/site/products/bulk', ['ids' => $some, 'action' => 'delete'])->assertOk();
    expect($site->products()->count())->toBe(3);
});

it('leaves other owners\' products alone in a bulk change and refuses nonsense', function () {
    [$site] = plShop(2);
    [$other] = plShop();
    $theirs = plProduct($other, 'Theirs', null, 5000);
    Sanctum::actingAs(User::find($site->user_id));

    $this->postJson('/api/me/site/products/bulk', ['ids' => [$theirs->id], 'action' => 'delete'])->assertOk()->assertJsonPath('changed', 0);
    expect(SiteProduct::whereKey($theirs->id)->exists())->toBeTrue();

    $this->postJson('/api/me/site/products/bulk', ['ids' => [], 'action' => 'hide'])->assertUnprocessable();
    $this->postJson('/api/me/site/products/bulk', ['ids' => [1], 'action' => 'explode'])->assertUnprocessable();
});
