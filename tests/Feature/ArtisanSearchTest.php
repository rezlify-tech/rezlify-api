<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
});

/** An approved artisan in a town (state/town slugs), optionally pinned at [lat, lng]. */
function makeArtisan(string $name, string $state, string $town, array $fields = [], ?array $pin = null): Shop
{
    $st = State::where('slug', $state)->firstOrFail();
    $city = City::where('state_id', $st->id)->where('slug', $town)->firstOrFail();

    $shop = new Shop(array_merge([
        'name' => $name,
        'description' => 'Good work at fair prices, every time.',
        'kind' => 'artisan',
        'trade' => 'barber',
        'extra_trades' => [],
        'service_modes' => ['walk_in'],
        'travel_km' => null,
        'state_id' => $st->id,
        'city_id' => $city->id,
        'address' => '1 Main Road',
        'latitude' => $pin[0] ?? null,
        'longitude' => $pin[1] ?? null,
    ], $fields));
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill([
        'status' => ShopStatus::Active,
        'approved_at' => now(),
        'services_status' => ($fields['trade'] ?? 'barber') ? 'active' : null,
    ])->save();

    return $shop;
}

it('lists artisans for a trade, closest first, and says how far each one is', function () {
    makeArtisan('Ondo Town Cuts', 'ondo', 'ondo');                                   // no pin: uses the town's centre
    makeArtisan('Babs Cuts', 'ondo', 'akure', ['service_modes' => ['home', 'walk_in'], 'travel_km' => 10], [7.2526, 5.1931]);

    $res = $this->getJson('/api/artisans?trade=barber&lat=7.26&lng=5.2')->assertOk();

    $res->assertJsonPath('meta.from', 'device')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.name', 'Babs Cuts')
        ->assertJsonPath('data.0.comesToYou', true)
        ->assertJsonPath('data.1.name', 'Ondo Town Cuts')
        ->assertJsonPath('data.1.comesToYou', false);

    expect($res->json('data.0.distanceKm'))->toBeLessThan(2);
    expect($res->json('data.1.distanceKm'))->toBeGreaterThan(30)->toBeLessThan(60);
});

it('shows home-service-only artisans only to customers inside their travel distance', function () {
    // Owo is about 40 km from Akure; this one travels 10 km and has no place to visit.
    makeArtisan('Owo Mobile Barber', 'ondo', 'owo', ['service_modes' => ['home'], 'travel_km' => 10]);

    $this->getJson('/api/artisans?trade=barber&lat=7.26&lng=5.2')->assertJsonPath('meta.total', 0);

    // Someone in Owo itself does see them.
    $this->getJson('/api/artisans?trade=barber&state=ondo&city=owo')
        ->assertJsonPath('meta.from', 'town')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.comesToYou', true);
});

it('leaves out artisans too far away, and businesses that are not showing', function () {
    \App\Models\Setting::set('business_subscriptions', 'on'); // so a business can lapse
    makeArtisan('Lagos Fade House', 'lagos', 'ikeja');
    makeArtisan('Waiting Barber', 'ondo', 'akure')->forceFill(['status' => ShopStatus::Pending])->save();
    makeArtisan('Lapsed Barber', 'ondo', 'akure')->forceFill(['subscription_ends_at' => now()->subDays(60)])->save();
    makeArtisan('Mama Tee Fabrics', 'ondo', 'akure', ['kind' => 'shop', 'trade' => null, 'service_modes' => null]);

    $this->getJson('/api/artisans?trade=barber&lat=7.26&lng=5.2')->assertJsonPath('meta.total', 0);
});

it('includes artisans who list the trade as one of their other trades', function () {
    makeArtisan('Sisi Styles', 'ondo', 'akure', ['trade' => 'tailor', 'extra_trades' => ['barber']]);
    makeArtisan('Only Tailor', 'ondo', 'akure', ['trade' => 'tailor']);

    $this->getJson('/api/artisans?trade=barber&state=ondo&city=akure')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.name', 'Sisi Styles');
});

it('lists everyone in a state when we only know the state', function () {
    makeArtisan('Babs Cuts', 'ondo', 'akure');
    makeArtisan('Owo Cuts', 'ondo', 'owo');
    makeArtisan('Lagos Fade House', 'lagos', 'ikeja');

    $this->getJson('/api/artisans?trade=barber&state=ondo')
        ->assertJsonPath('meta.from', 'none')
        ->assertJsonPath('meta.state', 'Ondo')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.distanceKm', null);
});

it('needs a real trade', function () {
    $this->getJson('/api/artisans?trade=astronaut')->assertJsonValidationErrors(['trade']);
    $this->getJson('/api/artisans')->assertJsonValidationErrors(['trade']);
});
