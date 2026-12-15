<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function vpPhoto(string $id, bool $complete = true): array
{
    return [
        'id' => $id,
        'alt_description' => 'a woman baking bread',
        'urls' => ['regular' => "https://images.unsplash.com/photo-{$id}?w=1080", 'small' => "https://images.unsplash.com/photo-{$id}?w=400"],
        'user' => ['name' => 'Ada Obi', 'links' => ['html' => 'https://unsplash.com/@ada']],
        'links' => ['html' => "https://unsplash.com/photos/{$id}"] + ($complete ? ['download_location' => "https://api.unsplash.com/photos/{$id}/download"] : []),
    ];
}

it('finds free photos with their credit and download address', function () {
    config(['unsplash.key' => 'k', 'unsplash.base_url' => 'https://api.unsplash.com']);
    Cache::flush();
    Http::fake(['api.unsplash.com/search/photos*' => Http::response(['total_pages' => 3, 'results' => [vpPhoto('abc'), vpPhoto('bad', false)]])]);
    Sanctum::actingAs(User::factory()->create());

    $r = test()->getJson('/api/me/videos/photos?q=african woman baking')->assertOk();

    expect($r->json('data'))->toHaveCount(1)
        ->and($r->json('data.0'))->toMatchArray(['id' => 'abc', 'photographer' => 'Ada Obi', 'download_location' => 'https://api.unsplash.com/photos/abc/download'])
        ->and($r->json('data.0.photographer_url'))->toContain('utm_source=rezlify')
        ->and($r->json('has_more'))->toBeTrue();
    Http::assertSent(fn ($req) => str_contains($req->url(), '/search/photos') && $req['orientation'] === 'portrait' && $req->hasHeader('Authorization', 'Client-ID k'));
});

it('says so when photos are not switched on', function () {
    config(['unsplash.key' => null]);
    Sanctum::actingAs(User::factory()->create());

    test()->getJson('/api/me/videos/photos?q=bread')->assertStatus(503);
});

it('tells Unsplash a photo was used, and only calls their own address', function () {
    config(['unsplash.key' => 'k']);
    Http::fake(['api.unsplash.com/*' => Http::response(['url' => 'x'])]);
    Sanctum::actingAs(User::factory()->create());

    test()->postJson('/api/me/videos/photos/track', ['download_location' => 'https://api.unsplash.com/photos/abc/download'])->assertOk();
    Http::assertSentCount(1);

    test()->postJson('/api/me/videos/photos/track', ['download_location' => 'https://evil.example.com/photos/abc/download'])->assertStatus(422);
    test()->postJson('/api/me/videos/photos/track', ['download_location' => 'http://api.unsplash.com/photos/abc/download'])->assertStatus(422);
    Http::assertSentCount(1);
});

it('needs a sign-in for photos', function () {
    test()->getJson('/api/me/videos/photos')->assertUnauthorized();
});
