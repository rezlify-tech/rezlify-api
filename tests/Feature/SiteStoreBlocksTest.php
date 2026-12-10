<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function ssbOwner(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'anchor', 'mode' => 'light', 'title' => 'Zuri', 'name' => 'ssb'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('lets the owner mark a product as featured, and shows when it was added', function () {
    ssbOwner();

    $created = $this->postJson('/api/me/site/products', ['name' => 'Red heels', 'price_naira' => 25000, 'is_featured' => true])
        ->assertCreated()->assertJsonPath('data.featured', true)->json('data');
    expect($created['created_at'])->not->toBeNull();

    $this->postJson('/api/me/site/products', ['name' => 'Plain tote', 'price_naira' => 12000])
        ->assertCreated()->assertJsonPath('data.featured', false);

    $this->patchJson("/api/me/site/products/{$created['id']}", ['is_featured' => false])->assertOk()->assertJsonPath('data.featured', false);
    $this->patchJson("/api/me/site/products/{$created['id']}", ['is_featured' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('is_featured');
});

it('accepts the store sections on a page', function () {
    $site = ssbOwner();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    foreach (['categories', 'promos', 'sale', 'logos'] as $type) {
        $this->postJson("/api/me/site/pages/{$page->id}/sections", ['type' => $type, 'variant' => 'default', 'content' => ['title' => 'Hello']])->assertCreated();
    }

    expect($page->sections()->pluck('type')->all())->toBe(['categories', 'promos', 'sale', 'logos']);

    $this->postJson("/api/me/site/pages/{$page->id}/sections", ['type' => 'nonsense', 'variant' => 'default'])->assertUnprocessable();
});

it('keeps a sale end date and banner rows in the section', function () {
    $site = ssbOwner();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $id = $site->pages()->first()->sections()->create(['type' => 'sale', 'variant' => 'default', 'content' => [], 'settings' => [], 'position' => 0])->id;

    $content = ['title' => 'Flash sale', 'endsAt' => '2026-12-20T18:00', 'items' => [['title' => 'Chairs', 'photo' => 'https://example.com/a.jpg']]];
    $this->patchJson("/api/me/site/sections/{$id}", ['content' => $content])->assertOk();

    expect($page->sections()->first()->content['endsAt'])->toBe('2026-12-20T18:00');
});
