<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function pcsOwner(): User
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'boutique', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'zuri'.random_int(100, 999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $user;
}

it('lets a product have a category, tidies it, and lets the owner clear it', function () {
    pcsOwner();

    $id = $this->postJson('/api/me/site/products', ['name' => 'Red heels', 'price_naira' => 25000, 'category' => '  Shoes '])
        ->assertCreated()->assertJsonPath('data.category', 'Shoes')->json('data.id');

    $this->postJson('/api/me/site/products', ['name' => 'Plain tote', 'price_naira' => 12000])
        ->assertCreated()->assertJsonPath('data.category', null);

    $this->patchJson("/api/me/site/products/{$id}", ['category' => 'Footwear'])->assertOk()->assertJsonPath('data.category', 'Footwear');
    $this->patchJson("/api/me/site/products/{$id}", ['category' => '   '])->assertOk()->assertJsonPath('data.category', null);

    $this->getJson('/api/me/site/products')->assertOk()->assertJsonCount(2, 'data');
});

it('refuses a category that is too long', function () {
    pcsOwner();

    $this->postJson('/api/me/site/products', ['name' => 'Red heels', 'price_naira' => 25000, 'category' => str_repeat('a', 41)])
        ->assertUnprocessable()->assertJsonValidationErrors('category');
});

it('puts a boutique\'s whole collection on its home page, with no separate shop page', function () {
    $pages = collect(\App\Support\SiteStarter::pages('boutique'));

    expect($pages->pluck('key')->all())->not->toContain('shop');

    $home = $pages->firstWhere('key', 'home');
    $products = collect($home['sections'])->filter(fn ($s) => $s[0] === 'products');

    expect($products)->toHaveCount(1)
        ->and($products->first()[2]['count'])->toBe(60);
});
