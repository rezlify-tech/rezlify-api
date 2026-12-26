<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteSection;
use App\Models\State;
use App\Models\User;
use App\Support\ImageStore;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Ada Stores', 'description' => 'A shop.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($shop->user->fresh());
    $this->site = $this->postJson('/api/me/site', ['template_key' => 'feast', 'mode' => 'light', 'title' => 'Ada Stores', 'name' => 'adastores'])->assertCreated()->json('data');
});

it('accepts audio, downloads and countdown sections', function () {
    $home = $this->site['pages'][0]['id'];

    foreach (['audio' => 'list', 'downloads' => 'rows', 'countdown' => 'boxes'] as $type => $variant) {
        $this->postJson("/api/me/site/pages/{$home}/sections", ['type' => $type, 'variant' => $variant, 'content' => ['title' => 'Mine']])->assertCreated();
    }

    expect(SiteSection::whereIn('type', ['audio', 'downloads', 'countdown'])->count())->toBe(3);
});

it('keeps a PDF and turns other files away', function () {
    Storage::fake(ImageStore::disk());
    $send = fn (string $body) => $this->call('POST', '/api/me/site/files', [], [], [], ['CONTENT_TYPE' => 'application/pdf', 'HTTP_ACCEPT' => 'application/json'], $body);

    $send("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF")->assertCreated()->assertJsonStructure(['data' => ['url', 'size']]);
    $send('<html><script>alert(1)</script></html>')->assertStatus(422);
    $send("%PDF-1.4\n".str_repeat('a', 3 * 1024 * 1024))->assertStatus(422);

    expect(Storage::disk(ImageStore::disk())->allFiles('sites'))->toHaveCount(1);
});
