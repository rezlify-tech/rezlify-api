<?php

use App\Models\Category;
use App\Models\Listing;
use App\Models\Order;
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
    config(['rezlify.listings.disk' => 'public', 'rezlify.listings.approval' => 'auto']);
    Storage::fake('public');
});

/** A bag of rice; override any field. */
function riceAd(array $overrides = [], array $specs = []): array
{
    return array_merge([
        'category' => 'rice-grains-flour',
        'title' => 'Mama Gold rice, 50kg bag',
        'description' => 'Original Mama Gold parboiled rice. Sealed bags, fresh stock. Delivery within Akure.',
        'condition' => 'brand_new',
        'price' => '78,000',
        'quantity' => '20',
        'state' => 'ondo',
        'city' => 'Akure',
        'delivery' => ['meetup', 'seller_delivery'],
        'specs' => array_merge([
            'type' => 'Rice',
            'brand' => 'Mama Gold',
            'pack_size' => '50kg',
            'unit' => 'Bag',
            'sale_type' => 'Retail',
            'best_before' => now('Africa/Lagos')->addMonths(8)->toDateString(),
        ], $specs),
        'photos' => [UploadedFile::fake()->image('bag.jpg', 1200, 1600)],
    ], $overrides);
}

it('has a Food & Groceries category with its own sub-categories', function () {
    $root = collect($this->getJson('/api/catalog/categories')->assertOk()->json('data'))->firstWhere('slug', 'food-groceries');

    expect($root)->not->toBeNull();
    expect(collect($root['children'])->pluck('slug')->all())->toBe([
        'rice-grains-flour', 'oils-spices-seasoning', 'provisions', 'drinks-water',
        'fresh-food', 'meat-fish-frozen', 'baby-food', 'household-supplies',
    ]);

    // Fresh and frozen food is perishable; packaged food isn't.
    expect(Category::where('slug', 'fresh-food')->value('is_perishable'))->toBeTrue();
    expect(Category::where('slug', 'meat-fish-frozen')->value('is_perishable'))->toBeTrue();
    expect(Category::where('slug', 'provisions')->value('is_perishable'))->toBeFalse();
});

it('posts a food ad, keeping its best-before date', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->post('/api/listings', riceAd(), ['Accept' => 'application/json'])->assertCreated();

    $listing = Listing::first();
    expect($listing->best_before->toDateString())->toBe(now('Africa/Lagos')->addMonths(8)->toDateString())
        ->and($listing->specs['unit'])->toBe('Bag');

    // Shown nicely on the item page.
    $rows = collect($this->getJson("/api/listings/{$listing->id}")->assertOk()->json('data.specs'));
    expect($rows->firstWhere('label', 'Best before')['value'])->toBe(now('Africa/Lagos')->addMonths(8)->format('j M Y'));
});

it('refuses food that is past its date, or not new', function () {
    Sanctum::actingAs(User::factory()->create());
    $headers = ['Accept' => 'application/json'];

    $this->post('/api/listings', riceAd(specs: ['best_before' => now()->subDay()->toDateString()]), $headers)
        ->assertJsonValidationErrors(['specs.best_before']);
    $this->post('/api/listings', riceAd(specs: ['best_before' => '31/12/2027']), $headers)
        ->assertJsonValidationErrors(['specs.best_before']);
    $this->post('/api/listings', riceAd(['condition' => 'foreign_used']), $headers)
        ->assertJsonValidationErrors(['condition']);
    $this->post('/api/listings', riceAd(specs: ['unit' => 'Truckload']), $headers)
        ->assertJsonValidationErrors(['specs.unit']);

    expect(Listing::count())->toBe(0);
});

it('asks for a minimum order only when selling wholesale', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->post('/api/listings', riceAd(specs: ['min_order' => '10']), ['Accept' => 'application/json'])->assertCreated();
    expect(Listing::latest('id')->first()->specs)->not->toHaveKey('min_order');

    $this->post('/api/listings', riceAd(specs: ['sale_type' => 'Wholesale', 'min_order' => '10']), ['Accept' => 'application/json'])->assertCreated();
    expect(Listing::latest('id')->first()->specs['min_order'])->toBe('10');
});

it('hides food from buyers once it is past its best-before date', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = $this->post('/api/listings', riceAd(specs: ['best_before' => now('Africa/Lagos')->addDays(3)->toDateString()]), ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    $this->getJson('/api/listings?category=food-groceries')->assertJsonPath('meta.total', 1);

    $this->travel(5)->days();

    $this->getJson('/api/listings?category=food-groceries')->assertJsonPath('meta.total', 0);
    $this->getJson("/api/listings/{$id}")->assertOk()
        ->assertJsonPath('data.isPastBestBefore', true);
    expect(Listing::find($id)->canBuyNow())->toBeFalse();
});

it('gives buyers a short window to report a problem with fresh food', function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed(DemoListingSeeder::class);
    $listing = Listing::where('title', 'like', 'iPhone 13%')->first(); // seller is verified with a payout account
    $seller = $listing->user;

    // Pretend it's fresh food.
    $listing->forceFill(['category_id' => Category::where('slug', 'fresh-food')->value('id')])->save();

    Sanctum::actingAs(User::factory()->create());
    $id = $this->postJson('/api/orders', ['listing_id' => $listing->id, 'delivery_method' => 'meetup'])->json('data.id');
    $this->postJson("/api/orders/{$id}/simulate-payment")->assertJsonPath('data.status', 'paid');

    Sanctum::actingAs($seller);
    $this->postJson("/api/orders/{$id}/handed-over")->assertOk();

    $order = Order::find($id);
    expect($order->autoReleaseHours())->toBe(min((int) \App\Support\AppSettings::get('auto_release_hours'), Order::PERISHABLE_RELEASE_HOURS));
    expect($order->auto_release_at->lte(now()->addHours(Order::PERISHABLE_RELEASE_HOURS)->addMinute()))->toBeTrue();
});
