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
        'id' => $id, 'imageWidth' => 4000, 'imageHeight' => 3000, 'pageURL' => "https://pixabay.com/photos/x-{$id}/", 'user' => 'Ada', 'tags' => 'choir, singing',
        'webformatURL' => "https://pixabay.com/get/w{$id}_640.jpg", 'largeImageURL' => "https://pixabay.com/get/l{$id}_1280.jpg",
    ];
}

it('says so when stock photos are not switched on', function () {
    stockOwner();
    config(['pixabay.key' => null]);

    $this->getJson('/api/me/site/stock-photos?q=church')->assertStatus(503)->assertJsonPath('enabled', false);
    $this->postJson('/api/me/site/stock-photos/use', ['id' => 1])->assertStatus(503);
});

it('searches a page at a time and says whether there is more', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);
    Http::fake(['pixabay.com/api*' => Http::response(['totalHits' => 90, 'hits' => [stockPhoto(11), stockPhoto(12)]])]);

    $this->getJson('/api/me/site/stock-photos?q=church&page=1')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', 11)
        ->assertJsonPath('data.0.photographer', 'Ada')
        ->assertJsonPath('has_more', true)
        ->assertJsonPath('page', 1);

    Http::assertSent(fn ($r) => $r['q'] === 'church' && $r['key'] === 'k' && $r['image_type'] === 'photo' && $r['safesearch'] === 'true');
});

it('shows popular picks when nothing is searched, and ends on the last page', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);
    Http::fake(['pixabay.com/api*' => Http::response(['totalHits' => 1, 'hits' => [stockPhoto(21)]])]);

    $this->getJson('/api/me/site/stock-photos')->assertOk()->assertJsonPath('has_more', false);
    Http::assertSent(fn ($r) => ! isset($r['q']));
});

it('keeps a search for a day so Pixabay is not asked twice', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);
    Http::fake(['pixabay.com/api*' => Http::response(['totalHits' => 1, 'hits' => [stockPhoto(22)]])]);

    $this->getJson('/api/me/site/stock-photos?q=choir')->assertOk();
    $this->getJson('/api/me/site/stock-photos?q=choir')->assertOk();
    Http::assertSentCount(1);
});

it('checks what is asked', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);

    $this->getJson('/api/me/site/stock-photos?page=0')->assertUnprocessable();
    $this->getJson('/api/me/site/stock-photos?orientation=wide')->assertUnprocessable();
    $this->postJson('/api/me/site/stock-photos/use', ['id' => 'abc'])->assertUnprocessable();
});

it('saves a picked photo on our own storage and gives back its address and the credit', function () {
    $site = stockOwner();
    config(['pixabay.key' => 'k']);
    Storage::fake('public');
    Http::fake([
        'pixabay.com/api*' => Http::response(['totalHits' => 1, 'hits' => [stockPhoto(31)]]),
        'pixabay.com/get/*' => Http::response(stockJpeg(), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $response = $this->postJson('/api/me/site/stock-photos/use', ['id' => 31])->assertCreated()
        ->assertJsonPath('data.credit.photographer', 'Ada');

    expect($response->json('data.url'))->toContain("sites/{$site->id}/sections");
    expect(Storage::disk('public')->allFiles("sites/{$site->id}/sections"))->toHaveCount(1);
});

it('only fetches pictures from Pixabay, whatever the browser says', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);
    Storage::fake('public');
    $bad = stockPhoto(41);
    $bad['largeImageURL'] = 'https://evil.example.com/x.jpg';
    Http::fake(['pixabay.com/api*' => Http::response(['totalHits' => 1, 'hits' => [$bad]])]);

    $this->postJson('/api/me/site/stock-photos/use', ['id' => 41])->assertUnprocessable();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example.com'));
});

it('refuses a photo that is gone', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);
    Http::fake(['pixabay.com/api*' => Http::response(['totalHits' => 0, 'hits' => []])]);

    $this->postJson('/api/me/site/stock-photos/use', ['id' => 51])->assertUnprocessable();
});

it('refuses something that is not a picture', function () {
    stockOwner();
    config(['pixabay.key' => 'k']);
    Storage::fake('public');
    Http::fake([
        'pixabay.com/api*' => Http::response(['totalHits' => 1, 'hits' => [stockPhoto(52)]]),
        'pixabay.com/get/*' => Http::response('not a picture', 200),
    ]);

    $this->postJson('/api/me/site/stock-photos/use', ['id' => 52])->assertUnprocessable();
});
