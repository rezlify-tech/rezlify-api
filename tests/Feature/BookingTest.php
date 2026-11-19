<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved artisan in Akure. */
function bookableArtisan(array $fields = []): Shop
{
    $ondo = State::where('slug', 'ondo')->first();
    $shop = new Shop(array_merge([
        'name' => 'Sisi Styles',
        'description' => 'Native and English wears for men and women.',
        'kind' => 'artisan',
        'trade' => 'tailor',
        'extra_trades' => ['barber'],
        'service_modes' => ['home', 'walk_in'],
        'travel_km' => 10,
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '5 Oyemekun Road, Akure',
    ], $fields));
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill([
        'status' => ShopStatus::Active,
        'approved_at' => now(),
        'services_status' => array_key_exists('trade', $fields) && $fields['trade'] === null ? null : 'active',
    ])->save();

    return $shop;
}

/** A complete tailor request; override any field. */
function tailorRequest(array $overrides = []): array
{
    return array_merge([
        'trade' => 'tailor',
        'mode' => 'walk_in',
        'when' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'),
        'note' => 'Senator for my brother\'s wedding, long sleeves, slim fit.',
        'details' => [
            'garment' => 'Senator or kaftan',
            'for_whom' => 'Man',
            'how_many' => 2,
            'fabric' => "I'll bring the fabric",
            'measure' => 'Measure me',
        ],
    ], $overrides);
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);

    $this->shop = bookableArtisan();
    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    $this->maker = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Tunde Bello'])->fresh();
});

it('gives the website the right questions for each trade the artisan offers', function () {
    $res = $this->getJson('/api/shops/sisi-styles/booking-form')->assertOk();

    $res->assertJsonPath('data.shop.name', 'Sisi Styles')
        ->assertJsonPath('data.shop.modes', ['home', 'walk_in'])
        ->assertJsonPath('data.trades.0.slug', 'tailor')
        ->assertJsonPath('data.trades.0.form.when.type', 'date')
        ->assertJsonPath('data.trades.1.slug', 'barber')
        ->assertJsonPath('data.trades.1.form.when.type', 'datetime');

    expect(collect($res->json('data.trades.0.form.fields'))->pluck('key'))->toContain('garment', 'fabric', 'measurements');
});

it('only takes bookings for approved artisans', function () {
    $this->shop->forceFill(['status' => ShopStatus::Pending])->save();
    $this->getJson('/api/shops/sisi-styles/booking-form')->assertNotFound();

    bookableArtisan(['name' => 'Mama Tee Fabrics', 'kind' => 'shop', 'trade' => null]);
    $this->getJson('/api/shops/mama-tee-fabrics/booking-form')->assertNotFound();
});

it('lets a customer send a tailor request with style photos', function () {
    Sanctum::actingAs($this->customer);

    $res = $this->post('/api/shops/sisi-styles/bookings', tailorRequest([
        'photos' => [UploadedFile::fake()->image('style.jpg')],
    ]), ['Accept' => 'application/json'])->assertCreated();

    $res->assertJsonPath('data.status', 'requested')
        ->assertJsonPath('data.trade.name', 'Tailor / fashion designer')
        ->assertJsonPath('data.details.0.label', 'What should they sew?')
        ->assertJsonPath('data.details.0.value', 'Senator or kaftan')
        ->assertJsonPath('data.details.2.value', 2)
        ->assertJsonPath('data.can.cancel', true);
    expect($res->json('data.photos'))->toHaveCount(1);
    expect($res->json('data.reference'))->toStartWith('RZK-');

    Notification::assertSentTo($this->maker, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_requested_artisan');
    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_requested');
});

it('asks for measurements only when the customer says they will send them', function () {
    Sanctum::actingAs($this->customer);
    $headers = ['Accept' => 'application/json'];
    $sending = tailorRequest();
    $sending['details']['measure'] = "I'll send my measurements";

    $this->post('/api/shops/sisi-styles/bookings', $sending, $headers)->assertJsonValidationErrors(['details.measurements']);

    $sending['details']['measurements'] = 'Chest 40, waist 34, sleeve 25';
    $this->post('/api/shops/sisi-styles/bookings', $sending, $headers)->assertCreated()
        ->assertJsonPath('data.details.5.value', 'Chest 40, waist 34, sleeve 25');
});

it('checks the request', function () {
    Sanctum::actingAs($this->customer);
    $headers = ['Accept' => 'application/json'];

    // A way of meeting they don't offer.
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(['mode' => 'drop_off']), $headers)->assertJsonValidationErrors(['mode']);
    // Coming to the customer needs an address.
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(['mode' => 'home']), $headers)->assertJsonValidationErrors(['address']);
    // A date in the past.
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(['when' => now()->subDays(2)->format('Y-m-d')]), $headers)->assertJsonValidationErrors(['when']);
    // The tailor's own questions.
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(['details' => ['garment' => 'Spacesuit']]), $headers)
        ->assertJsonValidationErrors(['details.garment', 'details.for_whom', 'details.fabric']);
    // Barbering needs a time, not just a date.
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(['trade' => 'barber', 'details' => ['for_whom' => 'Man']]), $headers)
        ->assertJsonValidationErrors(['when']);

    expect(Booking::count())->toBe(0);
});

it('does not let artisans book themselves, or one customer flood an artisan', function () {
    Sanctum::actingAs($this->maker);
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->assertUnprocessable();

    Sanctum::actingAs($this->customer);
    foreach (range(1, Booking::MAX_OPEN_PER_ARTISAN) as $i) {
        $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->assertCreated();
    }
    $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->assertUnprocessable();
});

it('lets the artisan accept, and the customer then sees where to go', function () {
    Sanctum::actingAs($this->customer);
    $id = $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->json('data.id');
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.shop.address', null); // not until accepted

    Sanctum::actingAs($this->maker);
    $this->getJson('/api/me/business/bookings?status=new')
        ->assertJsonPath('meta.counts.new', 1)
        ->assertJsonPath('data.0.customer.name', 'Tunde Bello')
        ->assertJsonPath('data.0.can.accept', true);

    $this->postJson("/api/bookings/{$id}/accept", ['reply' => 'See you on Saturday by 10am.'])->assertOk()
        ->assertJsonPath('data.status', 'accepted');
    $this->postJson("/api/bookings/{$id}/accept")->assertStatus(409);
    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_accepted');

    Sanctum::actingAs($this->customer);
    $this->getJson('/api/me/bookings')
        ->assertJsonPath('data.0.status', 'accepted')
        ->assertJsonPath('data.0.reply', 'See you on Saturday by 10am.')
        ->assertJsonPath('data.0.shop.address', '5 Oyemekun Road, Akure');
});

it('needs a reason to decline', function () {
    Sanctum::actingAs($this->customer);
    $id = $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->json('data.id');

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/decline")->assertJsonValidationErrors(['reply']);
    $this->postJson("/api/bookings/{$id}/decline", ['reply' => "I'm fully booked until December."])->assertOk()
        ->assertJsonPath('data.status', 'declined');

    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_declined');
});

it('lets only the customer cancel, and keeps bookings private', function () {
    Sanctum::actingAs($this->customer);
    $id = $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->json('data.id');

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/cancel")->assertForbidden();

    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->getJson("/api/bookings/{$id}")->assertNotFound();
    $this->postJson("/api/bookings/{$id}/cancel")->assertNotFound();

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/cancel", ['reason' => 'Found someone closer.'])->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.can.cancel', false);
    Notification::assertSentTo($this->maker, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_cancelled');
});

it('closes requests nobody answered in time', function () {
    Sanctum::actingAs($this->customer);
    $id = $this->post('/api/shops/sisi-styles/bookings', tailorRequest(), ['Accept' => 'application/json'])->json('data.id');

    $this->travel(Booking::ANSWER_WITHIN_HOURS + 1)->hours();

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/accept")->assertStatus(409);

    $this->artisan('bookings:expire')->assertSuccessful();
    expect(Booking::find($id)->status)->toBe('expired');
    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_expired');
});
