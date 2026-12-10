<?php

use App\Models\Site;
use App\Models\SitePreview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function splOwner(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'boutique', 'mode' => 'light', 'title' => 'Zuri Draft', 'name' => 'spl'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('makes a link that lasts an hour by default and shows the unpublished draft to anyone', function () {
    $site = splOwner();
    $this->postJson('/api/me/site/products', ['name' => 'Red heels', 'price_naira' => 25000])->assertCreated();
    $this->postJson('/api/me/site/products', ['name' => 'Hidden one', 'price_naira' => 1000, 'is_visible' => false])->assertCreated();
    expect($site->fresh()->published)->toBeNull();

    $link = $this->postJson('/api/me/site/preview-link')->assertCreated()->json('data');
    expect($link['token'])->toHaveLength(40);
    expect(abs(now()->addHour()->diffInSeconds($link['expires_at'], false)))->toBeLessThan(5);

    $this->app['auth']->forgetGuards();
    $this->getJson("/api/previews/{$link['token']}")
        ->assertOk()
        ->assertJsonPath('data.title', 'Zuri Draft')
        ->assertJsonPath('data.name', $site->name)
        ->assertJsonPath('data.template_key', 'boutique')
        ->assertJsonCount(1, 'data.products')
        ->assertJsonPath('data.products.0.name', 'Red heels')
        ->assertJsonPath('data.expires_at', $link['expires_at']);
});

it('lets the owner choose a shorter time but never more than an hour', function () {
    splOwner();

    $this->postJson('/api/me/site/preview-link', ['minutes' => 90])->assertUnprocessable()->assertJsonValidationErrors('minutes');
    $this->postJson('/api/me/site/preview-link', ['minutes' => 2])->assertUnprocessable();

    $link = $this->postJson('/api/me/site/preview-link', ['minutes' => 15])->assertCreated()->json('data');
    expect(abs(now()->addMinutes(15)->diffInSeconds($link['expires_at'], false)))->toBeLessThan(5);
});

it('stops working when it expires', function () {
    splOwner();
    $token = $this->postJson('/api/me/site/preview-link', ['minutes' => 10])->json('data.token');

    $this->travel(9)->minutes();
    $this->getJson("/api/previews/{$token}")->assertOk();

    $this->travel(2)->minutes();
    $this->getJson("/api/previews/{$token}")->assertNotFound();
    $this->getJson('/api/me/site/preview-link')->assertOk()->assertJsonPath('data', null);
});

it('keeps one link at a time and lets the owner stop sharing', function () {
    $site = splOwner();
    $first = $this->postJson('/api/me/site/preview-link')->json('data.token');
    $second = $this->postJson('/api/me/site/preview-link')->json('data.token');

    expect($first)->not->toBe($second);
    $this->getJson("/api/previews/{$first}")->assertNotFound();
    $this->getJson('/api/me/site/preview-link')->assertOk()->assertJsonPath('data.token', $second);
    expect($site->previews()->count())->toBe(1);

    $this->deleteJson('/api/me/site/preview-link')->assertOk();
    $this->getJson("/api/previews/{$second}")->assertNotFound();
});

it('does not show a switched-off website, a made-up link or serve guests the owner tools', function () {
    $site = splOwner();
    $token = $this->postJson('/api/me/site/preview-link')->json('data.token');

    $site->forceFill(['suspended_at' => now()])->save();
    $this->getJson("/api/previews/{$token}")->assertNotFound();
    $this->getJson('/api/previews/'.str_repeat('a', 40))->assertNotFound();

    $this->app['auth']->forgetGuards();
    $this->postJson('/api/me/site/preview-link')->assertUnauthorized();
});

it('removes its links when the website is deleted', function () {
    $site = splOwner();
    $this->postJson('/api/me/site/preview-link')->assertCreated();

    $site->delete();

    expect(SitePreview::count())->toBe(0);
});
