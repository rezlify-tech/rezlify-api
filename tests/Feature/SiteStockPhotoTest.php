<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function stockOwner(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'sp'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);
    Cache::flush();

    return $site;
}

function stockJpeg(): string
{
    $im = imagecreatetruecolor(40, 30);
    ob_start();
    imagejpeg($im);

    return (string) ob_get_clean();
}

function stockPhoto(int $id): array
{
    return [
        'id' => $id, 'width' => 4000, 'height' => 3000, 'url' => "https://www.pexels.com/photo/{$id}/", 'photographer' => 'Ada O.', 'alt' => 'People singing',
        'src' => ['medium' => "https://images.pexels.com/photos/{$id}/m.jpeg", 'large2x' => "https://images.pexels.com/photos/{$id}/big.jpeg"],
    ];
}

it('says so when stock photos are not switched on', function () {
    stockOwner();
    config(['pexels.key' => null]);

    $this->getJson('/api/me/site/stock-photos?q=church')->assertStatus(503)->assertJsonPath('enabled', false);
    $this->postJson('/api/me/site/stock-photos/use', ['id' => 1])->assertStatus(503);
});

it('searches a page at a time and says whether there is more', function () {
    stockOwner();
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/*' => Http::response(['photos' => [stockPhoto(11), stockPhoto(12)], 'next_page' => 'https://api.pexels.com/v1/search?page=2'])]);

    $this->getJson('/api/me/site/stock-photos?q=church&page=1')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', 11)
        ->assertJsonPath('data.0.photographer', 'Ada O.')
        ->assertJsonPath('has_more', true)
        ->assertJsonPath('page', 1);

    Http::assertSent(fn ($r) => str_contains($r->url(), '/search') && $r['query'] === 'church' && $r->hasHeader('Authorization', 'k'));
});

it('shows the curated picks when nothing is searched, and ends when Pexels has no next page', function () {
    stockOwner();
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/*' => Http::response(['photos' => [stockPhoto(21)]])]);

    $this->getJson('/api/me/site/stock-photos')->assertOk()->assertJsonPath('has_more', false);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/curated'));
});

it('checks what is asked', function () {
    stockOwner();
    config(['pexels.key' => 'k']);

    $this->getJson('/api/me/site/stock-photos?page=0')->assertUnprocessable();
    $this->getJson('/api/me/site/stock-photos?orientation=wide')->assertUnprocessable();
    $this->postJson('/api/me/site/stock-photos/use', ['id' => 'abc'])->assertUnprocessable();
});

it('saves a picked photo on our own storage and gives back its address and the credit', function () {
    $site = stockOwner();
    config(['pexels.key' => 'k']);
    Storage::fake('public');
    Http::fake([
        'api.pexels.com/*' => Http::response(stockPhoto(31)),
        'images.pexels.com/*' => Http::response(stockJpeg(), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $response = $this->postJson('/api/me/site/stock-photos/use', ['id' => 31])->assertCreated()
        ->assertJsonPath('data.credit.photographer', 'Ada O.');

    expect($response->json('data.url'))->toContain("sites/{$site->id}/sections");
    expect(Storage::disk('public')->allFiles("sites/{$site->id}/sections"))->toHaveCount(1);
});

it('only fetches pictures from Pexels, whatever the browser says', function () {
    stockOwner();
    config(['pexels.key' => 'k']);
    Storage::fake('public');
    $bad = stockPhoto(41);
    $bad['src']['large2x'] = 'https://evil.example.com/x.jpg';
    Http::fake(['api.pexels.com/*' => Http::response($bad)]);

    $this->postJson('/api/me/site/stock-photos/use', ['id' => 41])->assertUnprocessable();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example.com'));
});

it('refuses a photo that is gone', function () {
    stockOwner();
    config(['pexels.key' => 'k']);
    Http::fake(['api.pexels.com/*' => Http::response([], 404)]);

    $this->postJson('/api/me/site/stock-photos/use', ['id' => 51])->assertUnprocessable();
});

it('refuses something that is not a picture', function () {
    stockOwner();
    config(['pexels.key' => 'k']);
    Storage::fake('public');
    Http::fake([
        'api.pexels.com/*' => Http::response(stockPhoto(52)),
        'images.pexels.com/*' => Http::response('not a picture', 200),
    ]);

    $this->postJson('/api/me/site/stock-photos/use', ['id' => 52])->assertUnprocessable();
});
