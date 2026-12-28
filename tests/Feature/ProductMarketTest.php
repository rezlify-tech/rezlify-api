<?php

use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\State;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    $this->state = State::query()->forceCreate(['name' => 'Ondo', 'slug' => 'ondo']);
    $city = City::query()->forceCreate(['state_id' => $this->state->id, 'name' => 'Akure', 'slug' => 'akure']);
    Category::query()->forceCreate(['name' => 'Home', 'slug' => 'home-goods', 'is_active' => true]);
});

function pmProduct(User $user, array $extra = []): array
{
    Sanctum::actingAs($user);
    $site = new Site(['template_key' => 'mall', 'mode' => 'light', 'title' => 'Ada Home']);
    $site->user_id = $user->id;
    $site->save();
    $product = $site->products()->create($extra + ['name' => 'Standing fan', 'slug' => 'fan', 'price' => 2200000, 'track_stock' => true, 'stock' => 3, 'description' => 'A strong standing fan with three speeds.']);
    test()->post("/api/me/products/{$product->id}/photos", ['photos' => [UploadedFile::fake()->image('a.jpg', 600, 600)]], ['Accept' => 'application/json'])->assertCreated();

    return [$site, $product->fresh()];
}

function pmDetails(): array
{
    return ['category' => 'home-goods', 'condition' => 'brand_new', 'state' => 'ondo', 'city' => 'Akure', 'delivery' => ['meetup']];
}

it('lists a product, keeps one stock, and follows edits', function () {
    [$site, $product] = pmProduct($user = User::factory()->create());

    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertOk();
    $ad = Listing::query()->sole();
    expect($ad->title)->toBe('Standing fan')->and((int) $ad->quantity)->toBe(3)->and($ad->price)->toBe(2200000)->and($ad->photos()->count())->toBe(1);

    // Stock set on the product shows on the ad; none left marks it sold; restocking brings it back.
    $ad->forceFill(['status' => ListingStatus::Active, 'published_at' => now()])->save();
    $this->patchJson("/api/me/products/{$product->id}", ['stock' => 0])->assertOk();
    expect($ad->fresh()->status)->toBe(ListingStatus::Sold);
    $this->patchJson("/api/me/products/{$product->id}", ['stock' => 5, 'price_naira' => 25000])->assertOk();
    expect($ad->fresh()->status)->toBe(ListingStatus::Active)->and((int) $ad->fresh()->quantity)->toBe(5)->and($ad->fresh()->price)->toBe(2500000);

    // One line in the Products list, not two.
    $this->getJson('/api/me/products')->assertJsonPath('counts.all', 1)->assertJsonPath('data.0.market', $ad->fresh()->status->value);
    $this->getJson('/api/me/products?show=market')->assertJsonPath('meta.total', 1);

    // My ads cannot change it behind the product's back.
    $this->patchJson("/api/me/listings/{$ad->id}", ['status' => 'sold'])->assertStatus(422);

    $this->patchJson("/api/me/products/{$product->id}", ['track_stock' => false])->assertStatus(422);

    $this->deleteJson("/api/me/products/{$product->id}/market")->assertOk()->assertJsonPath('data.listing', null);
    expect(Listing::query()->count())->toBe(0)->and(SiteProduct::query()->count())->toBe(1);
});

it('takes the ad down when the product is deleted', function () {
    [$site, $product] = pmProduct(User::factory()->create());
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertOk();
    $this->deleteJson("/api/me/products/{$product->id}")->assertOk();
    expect(Listing::query()->count())->toBe(0);
});

it('says what is missing, and only lists your own product', function () {
    [$site, $product] = pmProduct($owner = User::factory()->create(), ['description' => 'Short', 'slug' => 'short']);
    $this->getJson("/api/me/products/{$product->id}/market")->assertOk()->assertJsonCount(1, 'data.problems');
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertStatus(422);

    Sanctum::actingAs(User::factory()->create());
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertNotFound();
});

it('moves product stock when the ad quantity is reserved and released', function () {
    [$site, $product] = pmProduct(User::factory()->create());
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertOk();
    $ad = Listing::query()->sole();

    Listing::query()->whereKey($ad->id)->decrement('quantity', 2);
    App\Services\Listings\ProductMarket::quantitiesChanged([$ad->id]);
    expect((float) $product->fresh()->stock)->toBe(1.0);
});

it('takes marketplace orders out of the product stock, and puts cancelled ones back', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false, 'rezlify.payments.expires_minutes' => 30]);
    [$site, $product] = pmProduct($seller = User::factory()->create());
    $seller->forceFill(['verified_at' => now()])->save();
    $seller->payoutAccounts()->forceCreate(['user_id' => $seller->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Ada Obi', 'is_default' => true, 'verified_at' => now()]);
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertOk();
    $ad = Listing::query()->sole();
    $ad->forceFill(['status' => ListingStatus::Active, 'published_at' => now()])->save();

    Sanctum::actingAs($buyer = User::factory()->create());
    $id = $this->postJson('/api/orders', ['listing_id' => $ad->id, 'quantity' => 2, 'delivery_method' => 'meetup'])->assertCreated()->json('data.id');
    expect((float) $product->fresh()->stock)->toBe(1.0)->and((int) $ad->fresh()->quantity)->toBe(1);

    // While it is being bought the seller cannot change what the buyer saw.
    Sanctum::actingAs($seller);
    $this->patchJson("/api/me/products/{$product->id}", ['price_naira' => 99000])->assertStatus(422);
    $this->deleteJson("/api/me/products/{$product->id}/market")->assertStatus(422);

    app(App\Services\Orders\OrderService::class)->cancel(App\Models\Order::query()->findOrFail($id), $buyer, 'Changed my mind');
    expect((float) $product->fresh()->stock)->toBe(3.0)->and((int) $ad->fresh()->quantity)->toBe(3);
});

it('keeps the item details, also after the product is edited', function () {
    Category::query()->where('slug', 'home-goods')->sole()->fields()->forceCreate(['key' => 'colour', 'label' => 'Colour', 'type' => 'text', 'is_required' => true]);
    [$site, $product] = pmProduct(User::factory()->create());

    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertStatus(422);
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails() + ['specs' => ['colour' => 'Black']])->assertOk()->assertJsonPath('data.listing.specs.colour', 'Black');

    $this->patchJson("/api/me/products/{$product->id}", ['price_naira' => 24000])->assertOk();
    expect(Listing::query()->sole()->specs)->toBe(['colour' => 'Black']);
});

it('sells by size, keeping each size on its own count', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false, 'rezlify.payments.expires_minutes' => 30]);
    [$site, $product] = pmProduct($seller = User::factory()->create());
    $seller->forceFill(['verified_at' => now()])->save();
    $seller->payoutAccounts()->forceCreate(['user_id' => $seller->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Ada Obi', 'is_default' => true, 'verified_at' => now()]);

    $this->putJson("/api/me/products/{$product->id}/sizes", ['sizes' => [['label' => 'M', 'stock' => 2], ['label' => 'L', 'stock' => 1]]])->assertOk();
    expect((float) $product->fresh()->stock)->toBe(3.0);
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertOk();
    $ad = Listing::query()->sole();
    $ad->forceFill(['status' => ListingStatus::Active, 'published_at' => now()])->save();
    $left = fn () => collect(App\Services\Listings\ProductMarket::sizes($ad->fresh()))->pluck('left', 'label')->all();

    Sanctum::actingAs($buyer = User::factory()->create());
    $order = ['listing_id' => $ad->id, 'delivery_method' => 'meetup'];
    $this->postJson('/api/orders', $order)->assertStatus(422);
    $this->postJson('/api/orders', $order + ['size' => 'L', 'quantity' => 2])->assertStatus(409);
    $id = $this->postJson('/api/orders', $order + ['size' => 'L'])->assertCreated()->assertJsonPath('data.listing.title', 'Standing fan (size L)')->json('data.id');
    expect($left())->toBe(['M' => 2, 'L' => 0])->and((int) $ad->fresh()->quantity)->toBe(2);

    // Going back for another size frees the first.
    $second = $this->postJson('/api/orders', $order + ['size' => 'M'])->assertCreated()->json('data.id');
    expect($second)->not->toBe($id)->and($left())->toBe(['M' => 1, 'L' => 1]);
    app(App\Services\Orders\OrderService::class)->cancel(App\Models\Order::query()->findOrFail($second), $buyer, 'No');
    expect($left())->toBe(['M' => 2, 'L' => 1])->and((float) $product->fresh()->stock)->toBe(3.0);

    // A website sale of a size shows on the ad.
    $product->variants()->orderBy('id')->first()->update(['stock' => 0]);
    expect((int) $ad->fresh()->quantity)->toBe(1)->and((float) $product->fresh()->stock)->toBe(1.0);

    // Saving again keeps what was typed, and taking sizes off keeps the total.
    Sanctum::actingAs($seller);
    $this->putJson("/api/me/products/{$product->id}/sizes", ['sizes' => [['label' => 'M', 'stock' => 4], ['label' => 'L', 'stock' => 1], ['label' => 'XL', 'stock' => 2]]])->assertOk();
    expect((int) $ad->fresh()->quantity)->toBe(7);
    $this->putJson("/api/me/products/{$product->id}/sizes", ['sizes' => []])->assertOk();
    expect((float) $product->fresh()->stock)->toBe(7.0)->and(App\Services\Listings\ProductMarket::sizes($ad->fresh()))->toBeNull();
});

it('adds building materials, which can be ordered by the hundred', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false, 'rezlify.payments.expires_minutes' => 30]);
    (require database_path('migrations/2027_02_16_000100_add_building_materials_and_optional_sizes.php'))->up();
    $cement = App\Models\Category::query()->where('slug', 'cement-blocks')->firstOrFail();
    expect($cement->parent->slug)->toBe('building-materials')->and($cement->fields()->pluck('key')->all())->toBe(['type', 'brand', 'unit']);

    [, $product] = pmProduct($seller = User::factory()->create());
    $seller->forceFill(['verified_at' => now()])->save();
    $seller->payoutAccounts()->forceCreate(['user_id' => $seller->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Ada Obi', 'is_default' => true, 'verified_at' => now()]);
    $this->putJson("/api/me/products/{$product->id}/market", pmDetails())->assertOk();
    $ad = Listing::query()->sole();
    $ad->forceFill(['status' => ListingStatus::Active, 'published_at' => now(), 'quantity' => 300])->saveQuietly();
    $order = ['listing_id' => $ad->id, 'delivery_method' => 'meetup', 'quantity' => 100];

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/orders', $order)->assertStatus(422);
    $ad->forceFill(['category_id' => $cement->id, 'specs' => ['type' => 'Cement', 'unit' => 'Bag']])->saveQuietly();
    expect(App\Support\BulkBuy::limit($ad->fresh()))->toBe(5000);
    $this->postJson('/api/orders', $order)->assertCreated()->assertJsonPath('data.listing.title', 'Standing fan × 100');
    expect((int) $ad->fresh()->quantity)->toBe(200);
});
