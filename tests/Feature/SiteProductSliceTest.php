<?php

use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function spsShop(int $count = 0): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'zuri'.random_int(100, 999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->publish();
    Sanctum::actingAs($user);

    for ($i = 1; $i <= $count; $i++) {
        spsProduct($site, "Item {$i}", $i % 2 ? 'Shoes' : 'Bags', $i * 1000);
    }

    return $site;
}

function spsProduct(Site $site, string $name, ?string $category, int $naira, array $extra = []): SiteProduct
{
    $product = new SiteProduct(['name' => $name, 'category' => $category, 'price' => $naira * 100, 'unit' => 'piece', 'min_quantity' => 1, 'quantity_step' => 1, 'track_stock' => false, 'is_visible' => true, ...$extra]);
    $product->slug = \Illuminate\Support\Str::slug($name).'-'.random_int(1000, 9999);
    $product->position = (int) $site->products()->max(Site::PRODUCT_SORT) + 1;
    $product->user_id = $site->user_id;
    $product->save();
    $site->products()->attach($product->id, ['sort' => $product->position]);

    return $product;
}

it('sends a slice with the total and the categories of the whole shop', function () {
    $site = spsShop(70);
    spsProduct($site, 'Hidden', 'Shoes', 1000, ['is_visible' => false]);

    $r = $this->getJson("/api/sites/{$site->name}/products?limit=24")->assertOk()
        ->assertJsonCount(24, 'data')->assertJsonPath('total', 70)->assertJsonPath('all', 70)
        ->assertJsonPath('categories.0.name', 'Bags')->assertJsonPath('categories.0.count', 35);
    expect($r->json('data.0.name'))->toBe('Item 1');

    $this->getJson("/api/sites/{$site->name}/products?limit=24&offset=48")->assertOk()->assertJsonCount(22, 'data')->assertJsonPath('data.0.name', 'Item 49');
    $this->getJson("/api/sites/{$site->name}/products")->assertOk()->assertJsonCount(60, 'data');
    $this->getJson("/api/sites/{$site->name}/products?limit=61")->assertUnprocessable();
});

it('searches, filters and sorts on the server', function () {
    $site = spsShop();
    spsProduct($site, 'Red heels', 'Shoes', 25000, ['compare_at_price' => 3000000]);
    spsProduct($site, 'Blue tote', 'Bags', 12000, ['is_featured' => true]);
    spsProduct($site, 'Gold watch', 'Watches', 90000);
    $u = "/api/sites/{$site->name}/products";

    $this->getJson("$u?q=HEELS")->assertJsonCount(1, 'data')->assertJsonPath('total', 1);
    $this->getJson("$u?category=Bags")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Blue tote');
    $this->getJson("$u?categories=Bags,Watches&sort=price_high")->assertJsonCount(2, 'data')->assertJsonPath('data.0.name', 'Gold watch');
    $this->getJson("$u?tab=sale")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Red heels');
    $this->getJson("$u?tab=featured")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Blue tote');
    $this->getJson("$u?tab=new")->assertJsonCount(3, 'data');
    $this->getJson("$u?min=20000&max=50000")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Red heels');
    $this->getJson("$u?sort=name")->assertJsonPath('data.0.name', 'Blue tote');
});

it('returns picked products in the order they were picked and can leave one out', function () {
    $site = spsShop();
    $a = spsProduct($site, 'Alpha', 'Shoes', 1000);
    $b = spsProduct($site, 'Beta', 'Shoes', 2000);
    $c = spsProduct($site, 'Gamma', 'Shoes', 3000);
    $u = "/api/sites/{$site->name}/products";

    $this->getJson("$u?ids={$c->id},{$a->id}")->assertJsonPath('data.0.name', 'Gamma')->assertJsonPath('data.1.name', 'Alpha');
    $this->getJson("$u?exclude={$b->id}")->assertJsonCount(2, 'data');
});

it('never sends hidden products or another shop\'s products', function () {
    $site = spsShop();
    spsProduct($site, 'Shown', 'Shoes', 1000);
    spsProduct($site, 'Secret', 'Shoes', 1000, ['is_visible' => false]);
    $other = spsShop();
    spsProduct($other, 'Theirs', 'Shoes', 1000);

    $this->getJson("/api/sites/{$site->name}/products?q=secret")->assertJsonCount(0, 'data');
    $this->getJson("/api/sites/{$site->name}/products")->assertJsonCount(1, 'data')->assertJsonPath('categories.0.count', 1);
});

it('gives the editor preview the same slice, only for the owner', function () {
    $site = spsShop(30);
    spsProduct($site, 'Secret', 'Shoes', 1000, ['is_visible' => false]);

    $this->getJson('/api/me/site/store-products?limit=10')->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('total', 30);
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/me/site/store-products')->assertUnauthorized();
});
