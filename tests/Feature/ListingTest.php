<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.listings.disk' => 'public', 'rezlify.listings.approval' => 'manual']);
    Storage::fake('public');
});

function phoneAd(array $overrides = []): array
{
    return array_merge([
        'category' => 'mobile-phones',
        'title' => 'iPhone 12 128GB, clean',
        'description' => 'UK used iPhone 12, Face ID works, battery 85%, no repairs.',
        'condition' => 'foreign_used',
        'price' => '350,000',
        'negotiable' => '1',
        'quantity' => '1',
        'state' => 'ondo',
        'city' => 'Akure',
        'delivery' => ['meetup'],
        'specs' => ['brand' => 'Apple', 'model' => 'iPhone 12', 'storage' => '128GB', 'battery_health' => '85', 'imei' => '356789012345678'],
        'photos' => [UploadedFile::fake()->image('front.jpg', 1200, 1600)],
    ], $overrides);
}

it('lists categories and locations', function () {
    $this->getJson('/api/catalog/categories')
        ->assertOk()
        ->assertJsonPath('data.0.slug', 'phones-tablets')
        ->assertJsonPath('data.0.children.0.slug', 'mobile-phones')
        ->assertJsonPath('data.0.children.0.fields.0.key', 'brand');

    $this->getJson('/api/catalog/locations')
        ->assertOk()
        ->assertJsonFragment(['name' => 'Ondo', 'slug' => 'ondo']);
});

it('posts an ad with photos for review', function () {
    Sanctum::actingAs($user = User::factory()->create());

    $res = $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json']);

    $res->assertCreated()
        ->assertJsonPath('data.status', 'pending_review')
        ->assertJsonPath('data.price', 35000000)
        ->assertJsonPath('data.location.city', 'Akure')
        ->assertJsonPath('data.photoCount', 1);

    $listing = Listing::first();
    expect($listing->user_id)->toBe($user->id)
        ->and($listing->specs['brand'])->toBe('Apple');
    Storage::disk('public')->assertExists($listing->photos()->first()->path);
});

it('goes live straight away when auto-approve is on', function () {
    config(['rezlify.listings.approval' => 'auto']);
    Sanctum::actingAs(User::factory()->create());

    $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'active');
});

it('checks the category fields, city and photos', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->post('/api/listings', phoneAd([
        'city' => 'Ikeja',                                  // not in Ondo
        'specs' => ['brand' => 'Nokia 3310', 'model' => ''], // invalid brand, missing model and storage
    ]), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['city', 'specs.brand', 'specs.model', 'specs.storage']);

    $this->post('/api/listings', phoneAd(['photos' => []]), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['photos']);

    $this->post('/api/listings', phoneAd(['category' => 'phones-tablets']), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['category']);
});

it('needs a signed-in user to post', function () {
    $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])->assertUnauthorized();
});

it('searches and filters live ads', function () {
    $this->seed(DemoListingSeeder::class);

    $this->getJson('/api/listings')->assertOk()->assertJsonPath('meta.total', 6);

    $this->getJson('/api/listings?q=macbook')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/listings?q=mac%20book')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/listings?q=Apple')->assertOk()->assertJsonPath('meta.total', 2);

    $this->getJson('/api/listings?category=phones-tablets')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/listings?category=laptops&brand=HP')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/listings?state=ondo')->assertOk()->assertJsonPath('meta.total', 3);
    $this->getJson('/api/listings?condition=brand_new')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/listings?min_price=400000&max_price=800000')->assertOk()->assertJsonPath('meta.total', 3);
    $this->getJson('/api/listings?verified=1')->assertOk()->assertJsonPath('meta.total', 4);
    $this->getJson('/api/listings?buy_now=1')->assertOk()->assertJsonPath('meta.total', 4);

    $this->getJson('/api/listings?sort=price_asc')->assertOk()->assertJsonPath('data.0.price', 650000);
});

it('finds ads by category name, details and parts of words', function () {
    $this->seed(DemoListingSeeder::class);
    $laptops = \App\Models\Listing::whereHas('category', fn ($q) => $q->where('slug', 'laptops'))->where('status', ListingStatus::Active)->count();
    expect($laptops)->toBeGreaterThan(0);

    // Nobody wrote "laptop" in the title, but the ads are in Laptops.
    $res = $this->getJson('/api/listings?q=laptop')->assertOk();
    expect($res->json('meta.total'))->toBeGreaterThanOrEqual($laptops)
        ->and(collect($res->json('data'))->pluck('category.slug'))->toContain('laptops');

    // Every word has to match somewhere: brand (a detail) + category.
    $this->getJson('/api/listings?q=hp%20laptop')->assertOk()->assertJsonPath('meta.total', 1);

    // Part of a word: "book" is inside "MacBook".
    expect($this->getJson('/api/listings?q=book')->json('meta.total'))->toBeGreaterThanOrEqual(1);
});

it('shows the item page, hides private specs, and lists similar ads', function () {
    $this->seed(DemoListingSeeder::class);
    $phone = Listing::where('title', 'like', 'iPhone 13%')->first();

    $res = $this->getJson("/api/listings/{$phone->id}")->assertOk()
        ->assertJsonPath('data.canBuyNow', true)
        ->assertJsonPath('data.seller.isVerified', true)
        ->assertJsonPath('data.seller.activeListings', 2)
        ->assertJsonPath('similar.0.category.slug', 'mobile-phones');

    expect(collect($res->json('data.specs'))->pluck('label'))->not->toContain('IMEI')
        ->and($res->json('data.highlights'))->toContain('Battery 88%');

    expect($phone->fresh()->views_count)->toBe(1);
});

it('hides pending ads from the public but not from the owner', function () {
    $owner = User::factory()->create();
    Sanctum::actingAs($owner);
    $id = $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])->json('data.id');

    $this->getJson("/api/listings/{$id}")->assertOk()->assertJsonPath('isOwner', true);

    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => ''])->getJson("/api/listings/{$id}")->assertNotFound();
    $this->getJson('/api/listings')->assertJsonPath('meta.total', 0);
});

it('lets moderators open ads that are waiting for review', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])->json('data.id');

    $moderator = User::factory()->create();
    $moderator->forceFill(['role' => \App\Enums\UserRole::Moderator])->save();
    app('auth')->forgetGuards();
    Sanctum::actingAs($moderator);

    $this->getJson("/api/listings/{$id}")
        ->assertOk()
        ->assertJsonPath('isOwner', false)
        ->assertJsonPath('isStaffPreview', true);
});

it("manages the seller's own ads", function () {
    config(['rezlify.listings.approval' => 'auto']);
    $seller = User::factory()->create();
    Sanctum::actingAs($seller);

    $id = $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])->json('data.id');

    $this->getJson('/api/me/listings')->assertOk()
        ->assertJsonPath('counts.all', 1)
        ->assertJsonPath('counts.active', 1);

    $this->patchJson("/api/me/listings/{$id}", ['status' => 'sold'])->assertOk()->assertJsonPath('data.status', 'sold');
    $this->getJson('/api/me/listings?tab=sold')->assertJsonPath('meta.total', 1);

    $this->patchJson("/api/me/listings/{$id}", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');

    $this->deleteJson("/api/me/listings/{$id}")->assertOk();
    expect(Listing::find($id))->toBeNull();
    $this->getJson('/api/me/listings')->assertJsonPath('counts.all', 0);
});

it("doesn't let you change someone else's ad", function () {
    config(['rezlify.listings.approval' => 'auto']);
    Sanctum::actingAs(User::factory()->create());
    $id = $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])->json('data.id');

    Sanctum::actingAs(User::factory()->create());
    $this->patchJson("/api/me/listings/{$id}", ['status' => 'sold'])->assertNotFound();
    $this->deleteJson("/api/me/listings/{$id}")->assertNotFound();

    expect(Listing::find($id)->status)->toBe(ListingStatus::Active);
});

it('sorts by most viewed and by most buyers chatting this week', function () {
    $this->seed(DemoListingSeeder::class);

    $hp = Listing::where('title', 'like', 'HP EliteBook%')->first();
    $ps5 = Listing::where('title', 'like', 'PS5%')->first();
    $hp->forceFill(['views_count' => 500])->save();

    $this->getJson('/api/listings?sort=popular')->assertOk()->assertJsonPath('data.0.id', $hp->id);

    // Two different buyers start chats about the PS5.
    foreach (range(1, 2) as $i) {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/conversations', ['listing_id' => $ps5->id, 'body' => 'Still available?'])->assertCreated();
    }
    app('auth')->forgetGuards();

    $this->getJson('/api/listings?sort=hot')->assertOk()->assertJsonPath('data.0.id', $ps5->id);
});

it('serves all homepage shelves in one request', function () {
    $this->seed(DemoListingSeeder::class);

    $this->getJson('/api/listings/shelves')
        ->assertOk()
        ->assertJsonCount(6, 'data.new')
        ->assertJsonCount(4, 'data.protected')
        ->assertJsonCount(1, 'data.bargains')
        ->assertJsonStructure(['data' => ['hot', 'popular', 'new', 'protected', 'bargains', 'verified']]);
});

it('records where a sold item was sold', function () {
    config(['rezlify.listings.approval' => 'auto']);
    Sanctum::actingAs(User::factory()->create());
    $id = $this->post('/api/listings', phoneAd(), ['Accept' => 'application/json'])->json('data.id');

    $this->patchJson("/api/me/listings/{$id}", ['status' => 'sold', 'sold_via' => 'rezlify'])->assertOk();
    expect(Listing::find($id)->sold_via)->toBe('rezlify');

    $this->patchJson("/api/me/listings/{$id}", ['status' => 'active'])->assertOk();
    expect(Listing::find($id)->sold_via)->toBeNull();
});
