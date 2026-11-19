<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\ArtisanAward;
use App\Models\Booking;
use App\Models\City;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Services\Artisans\Rankings;
use Carbon\CarbonImmutable;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved artisan in a town. */
function awardArtisan(string $name, string $state = 'ondo', string $town = 'akure', string $trade = 'barber'): Shop
{
    $s = State::where('slug', $state)->first();
    $shop = new Shop([
        'name' => $name,
        'description' => 'Clean cuts, fades and beards.',
        'kind' => 'artisan',
        'trade' => $trade,
        'service_modes' => ['walk_in'],
        'state_id' => $s->id,
        'city_id' => City::where('state_id', $s->id)->where('slug', $town)->value('id'),
        'address' => '1 Main Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** $n happy paid jobs for this shop, each from a different customer. */
function awardStars(Shop $shop, int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        $booking = new Booking();
        $booking->forceFill([
            'customer_id' => User::factory()->create()->id,
            'shop_id' => $shop->id,
            'trade' => $shop->trade,
            'mode' => 'walk_in',
            'status' => Booking::COMPLETED,
            'note' => 'Low cut and beard trim.',
            'when_type' => 'date',
            'wanted_at' => now(),
            'invoice_total' => 300_000,
            'completed_at' => now(),
        ])->save();
        app(Rankings::class)->award($booking->fresh());
    }
}

function lagosTime(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'Africa/Lagos');
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
});

it('crowns the No. 1 of each trade in each town, state and Nigeria when the month ends', function () {
    $this->travelTo(lagosTime('2026-10-10 12:00'));
    $a = awardArtisan('Akure Cuts');                         // Akure: 3
    $b = awardArtisan('Oba Barbers');                        // Akure: 4, wins Akure
    $c = awardArtisan('Ondo Town Fades', town: 'ondo');      // Ondo town: 5, wins Ondo town, Ondo state, Nigeria
    $d = awardArtisan('Ikeja Kings', 'lagos', 'ikeja');      // Lagos: 2, below the 3 needed
    awardStars($a, 3);
    awardStars($b, 4);
    awardStars($c, 5);
    awardStars($d, 2);

    // Not over yet: nothing to decide.
    $this->artisan('rankings:award', ['--period' => '2026-10'])->assertFailed();

    $this->travelTo(lagosTime('2026-11-01 00:20'));
    $this->artisan('rankings:award')->assertSuccessful();

    $won = ArtisanAward::with('shop')->get()->mapWithKeys(fn ($w) => [$w->place_key => $w->shop->name]);
    expect(ArtisanAward::count())->toBe(4)
        ->and($won['ng'])->toBe('Ondo Town Fades')
        ->and($won['state:'.$c->state_id])->toBe('Ondo Town Fades')
        ->and($won['town:'.$c->city_id])->toBe('Ondo Town Fades')
        ->and($won['town:'.$b->city_id])->toBe('Oba Barbers')
        ->and(ArtisanAward::where('shop_id', $d->id)->exists())->toBeFalse();

    expect(ArtisanAward::where('place_key', 'ng')->first()->title())->toBe('Top barber in Nigeria · October 2026');

    // One email per winner, listing all their wins.
    Notification::assertSentToTimes($c->user, RezlifyEmail::class, 1);
    Notification::assertSentTo($b->user, RezlifyEmail::class, fn ($n) => $n->kind === 'artisan_won');
    Notification::assertNotSentTo($a->user, RezlifyEmail::class);

    // Running again changes nothing and emails nobody.
    $this->travelTo(lagosTime('2026-11-02 00:20'));
    $this->artisan('rankings:award')->assertSuccessful();
    expect(ArtisanAward::count())->toBe(4);
    Notification::assertSentToTimes($c->user, RezlifyEmail::class, 1);
});

it('crowns the artisans of the year in January', function () {
    Setting::set('award_min_stars', 1); // a year then needs 4
    $this->travelTo(lagosTime('2026-03-05 10:00'));
    $a = awardArtisan('Akure Cuts');
    $b = awardArtisan('Oba Barbers');
    awardStars($a, 2);
    awardStars($b, 3);
    $this->travelTo(lagosTime('2026-09-05 10:00'));
    awardStars($a, 2); // 4 for the year

    $this->travelTo(lagosTime('2027-01-01 00:20'));
    $this->artisan('rankings:award')->assertSuccessful();

    $year = ArtisanAward::where('period_kind', 'year')->get();
    expect($year)->toHaveCount(3) // Akure, Ondo, Nigeria
        ->and($year->pluck('shop_id')->unique()->all())->toBe([$a->id])
        ->and($year->firstWhere('level', 'nigeria')->title())->toBe('Barber of the year in Nigeria · 2026');
});

it('shows wins on the business page', function () {
    $this->travelTo(lagosTime('2026-10-10 12:00'));
    $b = awardArtisan('Oba Barbers');
    awardStars($b, 3);
    $this->travelTo(lagosTime('2026-11-01 00:20'));
    $this->artisan('rankings:award');

    $this->getJson("/api/shops/{$b->slug}")
        ->assertOk()
        ->assertJsonPath('shop.awards.0.title', 'Top barber in Nigeria · October 2026')
        ->assertJsonPath('shop.awards.0.level', 'nigeria')
        ->assertJsonCount(3, 'shop.awards');
});

it('lets staff see winners and record gifts', function () {
    $this->travelTo(lagosTime('2026-10-10 12:00'));
    $b = awardArtisan('Oba Barbers');
    awardStars($b, 3);
    $this->travelTo(lagosTime('2026-11-01 00:20'));
    $this->artisan('rankings:award');

    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->getJson('/api/admin/awards')->assertNotFound();

    $staff = User::factory()->create();
    $staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($staff->fresh());

    $res = $this->getJson('/api/admin/awards')
        ->assertOk()
        ->assertJsonPath('meta.period', '2026-10')
        ->assertJsonPath('meta.periods.0.label', 'October 2026')
        ->assertJsonPath('meta.periods.0.waiting', 3)
        ->assertJsonPath('data.0.level', 'nigeria')
        ->assertJsonPath('data.0.artisan.name', 'Oba Barbers');
    $id = $res->json('data.0.id');

    $this->getJson('/api/admin/awards?level=town')->assertJsonCount(1, 'data');

    $this->postJson("/api/admin/awards/{$id}/gift", ['status' => 'sent'])->assertUnprocessable(); // say what was sent
    $this->postJson("/api/admin/awards/{$id}/gift", ['status' => 'sent', 'note' => '₦10,000 airtime and a certificate'])
        ->assertOk()
        ->assertJsonPath('data.gift.status', 'sent')
        ->assertJsonPath('data.gift.by', $staff->name);

    $this->getJson('/api/admin/awards?gift=waiting')->assertJsonCount(2, 'data');
});
