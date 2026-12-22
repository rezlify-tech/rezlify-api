<?php

use App\Models\Site;
use App\Models\SiteBasket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function sbiSite(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'market', 'mode' => 'light', 'title' => 'Ade Stores', 'name' => 'sbi'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();

    return $site;
}

it('sends the main photo of each product in the basket, or nothing when it has none', function () {
    $site = sbiSite();
    $with = $site->products()->create(['name' => 'Rice', 'slug' => 'rice', 'price' => 500000, 'stock' => 10, 'photos' => ['site-products/first.webp', 'site-products/second.webp']]);
    $without = $site->products()->create(['name' => 'Beans', 'slug' => 'beans', 'price' => 300000, 'stock' => 10]);

    $basket = SiteBasket::startFor($site);
    $basket->add($with->fresh(), 1);
    $basket->add($without->fresh(), 1);

    $lines = $basket->fresh()->summary()['lines'];

    expect($lines[0]['image'])->toEndWith('site-products/first.webp')
        ->and($lines[1]['image'])->toBeNull();
});
