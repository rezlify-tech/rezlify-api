<?php

use App\Enums\ShopStatus;
use App\Models\ArtisanStar;
use App\Models\Booking;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Services\Artisans\Rankings;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** An approved barber (or other trade) in a town. */
function rankedArtisan(string $name, string $state = 'ondo', string $town = 'akure', string $trade = 'barber'): Shop
{
    $s = State::where('slug', $state)->first();
    $shop = new Shop([
        'name' => $name,
        'description' => 'Clean cuts, fades and beards.',
        'kind' => 'artisan',
        'trade' => $trade,
        'service_modes' => ['walk_in', 'home'],
        'travel_km' => 10,
        'state_id' => $s->id,
        'city_id' => City::where('state_id', $s->id)->where('slug', $town)->value('id'),
        'address' => '1 Main Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** A finished, paid job for this shop. Returns whether it earned a star. */
function finishedJob(Shop $shop, ?User $customer = null, array $fields = []): bool
{
    $booking = new Booking();
    $booking->forceFill(array_merge([
        'customer_id' => ($customer ?? User::factory()->create())->id,
        'shop_id' => $shop->id,
        'trade' => $shop->trade,
        'mode' => 'walk_in',
        'status' => Booking::COMPLETED,
        'note' => 'Low cut and beard trim.',
        'when_type' => 'date',
        'wanted_at' => now(),
        'invoice_total' => 300_000,
        'completed_at' => now(),
    ], $fields))->save();

    return app(Rankings::class)->award($booking->fresh());
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
});

it('gives one star per happy paid job, but only one a month from the same customer', function () {
    $shop = rankedArtisan('Fade Masters');
    $tunde = User::factory()->create();

    expect(finishedJob($shop, $tunde))->toBeTrue()
        ->and(finishedJob($shop, $tunde))->toBeFalse()       // same customer, same month
        ->and(finishedJob($shop))->toBeTrue()                 // someone else
        ->and(finishedJob($shop, null, ['refunded_amount' => 100_000]))->toBeFalse() // refunded in part
        ->and(finishedJob($shop, null, ['status' => Booking::REFUNDED]))->toBeFalse();

    expect($shop->fresh()->stars_count)->toBe(2);

    // Next month Tunde's repeat visit counts again.
    $this->travel(1)->months();
    expect(finishedJob($shop, $tunde))->toBeTrue()
        ->and($shop->fresh()->stars_count)->toBe(3);
});

it('ranks artisans by town, state and Nigeria', function () {
    $a = rankedArtisan('Akure Cuts');                    // Akure, 3 stars
    $b = rankedArtisan('Oba Barbers');                   // Akure, 1 star
    $c = rankedArtisan('Ondo Town Fades', town: 'ondo'); // Ondo town, 2 stars
    $d = rankedArtisan('Ikeja Kings', 'lagos', 'ikeja'); // Lagos, 4 stars
    $e = rankedArtisan('Akure Tailor', trade: 'tailor'); // another trade
    foreach ([[$a, 3], [$b, 1], [$c, 2], [$d, 4], [$e, 5]] as [$shop, $n]) {
        for ($i = 0; $i < $n; $i++) {
            finishedJob($shop);
        }
    }

    $this->getJson('/api/rankings?trade=barber&level=town&state=ondo&city=akure')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.artisan.name', 'Akure Cuts')
        ->assertJsonPath('data.0.rank', 1)
        ->assertJsonPath('data.0.stars', 3)
        ->assertJsonPath('data.1.artisan.name', 'Oba Barbers')
        ->assertJsonPath('meta.place', 'Akure')
        ->assertJsonPath('meta.isCurrent', true);

    $this->getJson('/api/rankings?trade=barber&level=state&state=ondo')
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.1.artisan.name', 'Ondo Town Fades');

    $this->getJson('/api/rankings?trade=barber')
        ->assertJsonPath('meta.place', 'Nigeria')
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.0.artisan.name', 'Ikeja Kings');

    $this->getJson('/api/rankings?trade=tailor')->assertJsonCount(1, 'data');
});

it('starts each month fresh but keeps the year and past months', function () {
    $a = rankedArtisan('Akure Cuts');
    $b = rankedArtisan('Oba Barbers');
    finishedJob($a);
    finishedJob($a);
    $lastMonth = now('Africa/Lagos')->format('Y-m');

    $this->travel(1)->months();
    finishedJob($b);

    $this->getJson('/api/rankings?trade=barber')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.artisan.name', 'Oba Barbers');
    $this->getJson("/api/rankings?trade=barber&period={$lastMonth}")
        ->assertJsonPath('data.0.artisan.name', 'Akure Cuts')
        ->assertJsonPath('meta.isCurrent', false);

    $year = now('Africa/Lagos')->format('Y');
    if (substr($lastMonth, 0, 4) === $year) { // both months in the same year
        $this->getJson('/api/rankings?trade=barber&period=year')
            ->assertJsonPath('data.0.artisan.name', 'Akure Cuts')
            ->assertJsonPath('data.0.stars', 2)
            ->assertJsonPath('meta.periodLabel', $year);
    }
});

it('breaks ties by who got there first, and hides artisans who stopped', function () {
    $a = rankedArtisan('First Cuts');
    $b = rankedArtisan('Second Cuts');
    finishedJob($a);
    $this->travel(1)->minutes();
    finishedJob($b);

    $this->getJson('/api/rankings?trade=barber')->assertJsonPath('data.0.artisan.name', 'First Cuts');

    $a->forceFill(['services_status' => 'paused'])->save();
    app('cache')->forever('rankings:version', 99); // as when the next star lands
    $this->getJson('/api/rankings?trade=barber')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.artisan.name', 'Second Cuts');
});

it('checks the request', function () {
    $this->getJson('/api/rankings?trade=pilot')->assertUnprocessable();
    $this->getJson('/api/rankings?trade=barber&level=town&state=ondo')->assertUnprocessable();
    $this->getJson('/api/rankings?trade=barber&level=state&state=atlantis')->assertNotFound();
    $this->getJson('/api/rankings?trade=barber&period=2099-01')->assertUnprocessable();
});

it('shows stars and the standing on the business page and in lists', function () {
    $a = rankedArtisan('Akure Cuts');
    $b = rankedArtisan('Oba Barbers');
    finishedJob($b);
    finishedJob($b);
    finishedJob($a);

    $this->getJson("/api/shops/{$a->slug}")
        ->assertOk()
        ->assertJsonPath('shop.ranking.stars', 1)
        ->assertJsonPath('shop.ranking.monthStars', 1)
        ->assertJsonPath('shop.ranking.places.0.level', 'town')
        ->assertJsonPath('shop.ranking.places.0.place', 'Akure')
        ->assertJsonPath('shop.ranking.places.0.rank', 2)
        ->assertJsonPath('shop.ranking.places.2.level', 'nigeria');

    $this->getJson('/api/artisans?trade=barber&state=ondo&city=akure')
        ->assertOk()
        ->assertJsonFragment(['name' => 'Oba Barbers', 'stars' => 2]);

    expect(ArtisanStar::count())->toBe(3);
});

it('lists the leaders of every trade for the Top artisans page', function () {
    $a = rankedArtisan('Akure Cuts');
    $b = rankedArtisan('Oba Barbers');
    $t = rankedArtisan('Sisi Styles', trade: 'tailor');
    $l = rankedArtisan('Ikeja Kings', 'lagos', 'ikeja');
    finishedJob($b);
    finishedJob($b);
    finishedJob($a);
    finishedJob($t);
    finishedJob($l);
    finishedJob($l);
    finishedJob($l);

    $res = $this->getJson('/api/rankings/leaders?level=town&state=ondo&city=akure')
        ->assertOk()
        ->assertJsonPath('meta.place', 'Akure')
        ->assertJsonCount(2, 'data');
    $byTrade = collect($res->json('data'))->keyBy('trade.slug');
    expect($byTrade['barber']['top'][0]['artisan']['name'])->toBe('Oba Barbers')
        ->and($byTrade['barber']['top'][1]['artisan']['name'])->toBe('Akure Cuts')
        ->and($byTrade['tailor']['top'])->toHaveCount(1);

    $this->getJson('/api/rankings/leaders')
        ->assertJsonPath('meta.place', 'Nigeria');
    $nigeria = collect($this->getJson('/api/rankings/leaders')->json('data'))->keyBy('trade.slug');
    expect($nigeria['barber']['top'][0]['artisan']['name'])->toBe('Ikeja Kings')
        ->and($nigeria['barber']['top'])->toHaveCount(3);

    $this->getJson('/api/rankings/leaders?level=town&state=lagos&city=ikeja')
        ->assertJsonCount(1, 'data');
});
