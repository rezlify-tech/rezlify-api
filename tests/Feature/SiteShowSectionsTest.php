<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteSection;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('accepts listings, a timeline and before and after', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Ada Stores', 'description' => 'A shop.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'feast', 'mode' => 'light', 'title' => 'Ada Stores', 'name' => 'adastores'])->assertCreated()->json('data');
    $home = $site['pages'][0]['id'];

    foreach (['listings' => 'cards', 'timeline' => 'line', 'beforeafter' => 'slider'] as $type => $variant) {
        $this->postJson("/api/me/site/pages/{$home}/sections", ['type' => $type, 'variant' => $variant, 'content' => ['title' => 'Mine']])->assertCreated();
    }

    expect(SiteSection::whereIn('type', ['listings', 'timeline', 'beforeafter'])->count())->toBe(3);
});
