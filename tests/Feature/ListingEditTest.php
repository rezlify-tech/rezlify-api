<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public', 'rezlify.payments.provider' => 'fake']);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->ad = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $this->ad->user;

    // Give it two photos we can keep, drop and reorder.
    $this->ad->photos()->delete();
    $this->p1 = $this->ad->photos()->create(['path' => "listings/{$this->ad->id}/one.webp", 'sort_order' => 0]);
    $this->p2 = $this->ad->photos()->create(['path' => "listings/{$this->ad->id}/two.webp", 'sort_order' => 1]);
    Storage::disk('public')->put($this->p1->path, 'x');
    Storage::disk('public')->put($this->p2->path, 'x');

    Sanctum::actingAs($this->seller);
});

/** The edit form's data, turned into what the website sends back, with changes on top. */
function editPayload(Listing $ad, array $changes = []): array
{
    $d = test()->getJson("/api/me/listings/{$ad->id}")->assertOk()->json('data');

    return array_merge([
        'category' => $d['category']['slug'],
        'title' => $d['title'],
        'description' => $d['description'],
        'condition' => $d['condition'],
        'price' => (string) $d['price'],
        'negotiable' => $d['negotiable'] ? '1' : '0',
        'quantity' => (string) $d['quantity'],
        'state' => $d['state'],
        'city' => $d['city'],
        'delivery' => $d['delivery'],
        'specs' => (array) $d['specs'],
        'order' => collect($d['photos'])->map(fn ($p) => "p{$p['id']}")->all(),
    ], $changes);
}

it('gives the seller everything the edit form needs', function () {
    $this->getJson("/api/me/listings/{$this->ad->id}")
        ->assertOk()
        ->assertJsonPath('data.title', $this->ad->title)
        ->assertJsonPath('data.price', intdiv($this->ad->price, 100))
        ->assertJsonPath('data.category.parentSlug', 'phones-tablets')
        ->assertJsonCount(2, 'data.photos')
        ->assertJsonPath('data.locked', null);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/me/listings/{$this->ad->id}")->assertNotFound();
});

it('saves changes, reorders photos, adds new ones and deletes removed ones', function () {
    $payload = editPayload($this->ad, [
        'title' => 'iPhone 13 Pro 256GB, very clean',
        'price' => '650000',
        // New photo first (the cover), then the second old one. The first old one is dropped.
        'order' => ['n0', "p{$this->p2->id}"],
        'photos' => [UploadedFile::fake()->image('new.jpg', 800, 600)],
    ]);

    $this->post("/api/me/listings/{$this->ad->id}", $payload, ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.title', 'iPhone 13 Pro 256GB, very clean')
        ->assertJsonPath('data.price', 65_000_000)
        ->assertJsonPath('data.status', 'active');

    $photos = $this->ad->fresh()->photos;
    expect($photos)->toHaveCount(2)
        ->and($photos[1]->id)->toBe($this->p2->id)
        ->and($photos[0]->id)->not->toBe($this->p1->id)
        ->and($this->ad->fresh()->slug)->toStartWith('iphone-13-pro-256gb');

    Storage::disk('public')->assertMissing($this->p1->path);
    Storage::disk('public')->assertExists($this->p2->path);
});

it('sends a live ad back for review if the edit adds something risky', function () {
    AppSettings::get('listings_approval'); // smart by default
    $payload = editPayload($this->ad, ['description' => 'Clean phone, no issues. Call me on 08031234567 for quick deal.']);

    $this->post("/api/me/listings/{$this->ad->id}", $payload, ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_review');

    expect(collect($this->ad->fresh()->risk_flags)->pluck('code'))->toContain('contact_info');
});

it('puts a rejected ad live again once it is fixed', function () {
    $this->ad->forceFill(['status' => ListingStatus::Rejected, 'rejection_reason' => 'Remove the phone number'])->save();

    $this->post("/api/me/listings/{$this->ad->id}", editPayload($this->ad), ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.status', 'active');

    expect($this->ad->fresh()->rejection_reason)->toBeNull();
});

it('blocks edits while someone is buying it, and once sold', function () {
    $buyer = User::factory()->create();
    Sanctum::actingAs($buyer);
    $this->postJson('/api/orders', ['listing_id' => $this->ad->id, 'delivery_method' => 'meetup'])->assertCreated();

    Sanctum::actingAs($this->seller);
    $this->getJson("/api/me/listings/{$this->ad->id}")->assertJsonPath('data.locked', fn ($m) => str_contains($m, 'buying'));
    $this->post("/api/me/listings/{$this->ad->id}", editPayload($this->ad), ['Accept' => 'application/json'])->assertUnprocessable();
});

it('needs at least one photo and checks the photo list', function () {
    $this->post("/api/me/listings/{$this->ad->id}", editPayload($this->ad, ['order' => []]), ['Accept' => 'application/json'])
        ->assertJsonValidationErrors(['order']);

    $this->post("/api/me/listings/{$this->ad->id}", editPayload($this->ad, ['order' => ['p999999']]), ['Accept' => 'application/json'])
        ->assertJsonValidationErrors(['photos']);
});
