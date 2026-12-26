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

it('keeps a section the owner added when they move to another design', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Grace Chapel', 'description' => 'A church.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'hearth', 'mode' => 'dark', 'title' => 'Grace Chapel', 'name' => 'gracechapel'])->assertCreated()->json('data');
    $home = $site['pages'][0]['id'];
    $this->postJson("/api/me/site/pages/{$home}/sections", ['type' => 'logos', 'variant' => 'default', 'content' => ['title' => 'Our partners', 'items' => [['name' => 'Akure Youth Network']]]])->assertCreated();

    $this->postJson('/api/me/site/template', ['template_key' => 'feast'])->assertOk();

    expect(SiteSection::where('type', 'logos')->count())->toBe(1);
});

it('accepts video, opening hours and branches', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Ada Stores', 'description' => 'A shop.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());

    $site = $this->postJson('/api/me/site', ['template_key' => 'feast', 'mode' => 'light', 'title' => 'Ada Stores', 'name' => 'adastores'])->assertCreated()->json('data');
    $home = $site['pages'][0]['id'];

    foreach (['video' => 'feature', 'hours' => 'list', 'branches' => 'cards'] as $type => $variant) {
        $this->postJson("/api/me/site/pages/{$home}/sections", ['type' => $type, 'variant' => $variant, 'content' => ['title' => 'Mine']])->assertCreated();
    }

    expect(SiteSection::whereIn('type', ['video', 'hours', 'branches'])->count())->toBe(3);
});
