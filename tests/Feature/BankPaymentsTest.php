<?php

use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\Order;
use App\Models\PayoutAccount;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use App\Services\Payments\FakePaymentProvider;
use App\Services\Payments\OffPaymentProvider;
use App\Services\Payments\PaymentProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake']);
    $this->seed(StateCitySeeder::class);
    $city = City::query()->first();

    $seller = User::factory()->create();
    $seller->forceFill(['verified_at' => now()])->save();
    PayoutAccount::create([
        'user_id' => $seller->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789',
        'account_last4' => '6789', 'account_name' => 'Test Seller', 'is_default' => true,
    ])->forceFill(['verified_at' => now()])->save();

    $category = Category::create(['name' => 'Phones', 'slug' => 'bank-test-phones']);
    $this->phone = (new Listing)->forceFill([
        'user_id' => $seller->id, 'category_id' => $category->id, 'title' => 'A test phone', 'description' => 'For the test.',
        'price' => 5_000_000, 'condition' => 'brand_new', 'quantity' => 1, 'delivery_options' => ['meetup'],
        'state_id' => $city->state_id, 'city_id' => $city->id, 'status' => 'active', 'published_at' => now(),
    ]);
    $this->phone->save();
});

function bankServer(string $environment): void
{
    app()['env'] = $environment;
    app()->forgetInstance(PaymentProvider::class);
}

it('never uses the pretend bank on a server on the internet', function () {
    expect(app(PaymentProvider::class))->toBeInstanceOf(FakePaymentProvider::class);

    foreach (['staging', 'production'] as $environment) {
        bankServer($environment);
        expect(app(PaymentProvider::class))->toBeInstanceOf(OffPaymentProvider::class)
            ->and($this->phone->fresh()->canBuyNow())->toBeFalse();
    }

    config(['rezlify.payments.provider' => 'vfd']);
    expect($this->phone->fresh()->canBuyNow())->toBeTrue();
});

it('hides Buy now and refuses an order there, without reserving the item', function () {
    bankServer('staging');
    $before = $this->phone->quantity;

    $this->getJson('/api/listings?buy_now=1')->assertOk()->assertJsonCount(0, 'data');

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/orders', ['listing_id' => $this->phone->id, 'delivery_method' => 'meetup'])
        ->assertStatus(422)
        ->assertJsonPath('message', "Buy now isn't open yet. You can still chat with the seller.");

    expect($this->phone->fresh()->quantity)->toBe($before)
        ->and(Order::count())->toBe(0);
});
