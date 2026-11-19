<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\Review;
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

/** An approved barber in Akure. */
function reviewedArtisan(): Shop
{
    $ondo = State::where('slug', 'ondo')->first();
    $shop = new Shop([
        'name' => 'Fade Masters',
        'description' => 'Clean cuts, fades and beards.',
        'kind' => 'artisan',
        'trade' => 'barber',
        'service_modes' => ['walk_in'],
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '3 Oja Oba Road, Akure',
    ]);
    $shop->user_id = User::factory()->create(['name' => 'Segun Ade'])->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** A booking for the shop by the customer, in the given status. Returns its id. */
function reviewableBooking(Shop $shop, User $customer, string $status = Booking::COMPLETED): string
{
    $booking = new Booking();
    $booking->forceFill([
        'customer_id' => $customer->id,
        'shop_id' => $shop->id,
        'trade' => 'barber',
        'mode' => 'walk_in',
        'status' => $status,
        'note' => 'Low cut and beard trim, please.',
        'when_type' => 'date',
        'wanted_at' => now(),
        'invoice_items' => [['label' => 'Haircut', 'amount' => 300_000]],
        'invoice_total' => 300_000,
        'fee_amount' => 10_000,
        'charge_amount' => 0,
        'artisan_amount' => 290_000,
        'paid_at' => now(),
        'completed_at' => $status === Booking::COMPLETED ? now() : null,
    ])->save();

    return $booking->id;
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);

    $this->shop = reviewedArtisan();
    $this->maker = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Tunde Bello'])->fresh();
});

it('lets the customer rate a finished job with photos of the work', function () {
    $id = reviewableBooking($this->shop, $this->customer);
    Sanctum::actingAs($this->customer);

    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.review', true)->assertJsonPath('data.review', null);

    $this->post("/api/bookings/{$id}/review", [
        'rating' => 5,
        'comment' => 'Sharp fade, on time, very neat shop.',
        'photos' => [UploadedFile::fake()->image('cut.jpg', 800, 800)],
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.review.rating', 5)
        ->assertJsonPath('data.review.comment', 'Sharp fade, on time, very neat shop.')
        ->assertJsonCount(1, 'data.review.photos')
        ->assertJsonPath('data.can.review', true); // can still change it for 7 days

    expect($this->maker->fresh()->rating_count)->toBe(1)
        ->and((float) $this->maker->fresh()->rating_avg)->toBe(5.0);
    Notification::assertSentTo($this->maker, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_reviewed');
});

it('only takes reviews from the customer, once the job is complete', function () {
    $paid = reviewableBooking($this->shop, $this->customer, Booking::PAID);
    $done = reviewableBooking($this->shop, $this->customer);

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$paid}/review", ['rating' => 4])->assertUnprocessable();
    $this->postJson("/api/bookings/{$done}/review", [])->assertUnprocessable()->assertJsonValidationErrors('rating');

    Sanctum::actingAs($this->maker);
    $this->getJson("/api/bookings/{$done}")->assertJsonPath('data.can.review', false);
    $this->postJson("/api/bookings/{$done}/review", ['rating' => 5])->assertForbidden();

    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->postJson("/api/bookings/{$done}/review", ['rating' => 1])->assertNotFound();

    expect(Review::count())->toBe(0);
});

it('lets the customer change the review for 7 days, then locks it', function () {
    $id = reviewableBooking($this->shop, $this->customer);
    Sanctum::actingAs($this->customer);

    $this->post("/api/bookings/{$id}/review", ['rating' => 2, 'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]], ['Accept' => 'application/json'])
        ->assertCreated();
    $this->post("/api/bookings/{$id}/review", ['rating' => 4, 'comment' => 'He fixed the line-up for free.', 'photos' => [UploadedFile::fake()->image('c.jpg')]], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.review.rating', 4)
        ->assertJsonCount(1, 'data.review.photos'); // new photos replace the old

    expect(Review::count())->toBe(1)
        ->and((float) $this->maker->fresh()->rating_avg)->toBe(4.0);
    Notification::assertSentToTimes($this->maker, RezlifyEmail::class, 1); // emailed once, not on edits

    $this->travel(8)->days();
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.review', false);
    $this->postJson("/api/bookings/{$id}/review", ['rating' => 1])->assertUnprocessable();
});

it('lets the artisan reply once, and shows the reviews on the business page', function () {
    $id = reviewableBooking($this->shop, $this->customer);
    $other = User::factory()->create(['name' => 'Bisi Ola'])->fresh();
    $id2 = reviewableBooking($this->shop, $other);

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/review", ['rating' => 5, 'comment' => 'Best barber in Akure.'])->assertCreated();
    $this->travel(1)->minutes();
    Sanctum::actingAs($other);
    $this->postJson("/api/bookings/{$id2}/review", ['rating' => 3])->assertCreated();

    Sanctum::actingAs($this->maker);
    $booking = $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.reply', true);
    $reviewId = $booking->json('data.review.id');
    $this->postJson("/api/reviews/{$reviewId}/reply", ['reply' => 'Thank you, see you next time!'])->assertOk();
    $this->postJson("/api/reviews/{$reviewId}/reply", ['reply' => 'Again'])->assertUnprocessable();
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.reply', false)->assertJsonPath('data.review.reply', 'Thank you, see you next time!');

    $this->getJson("/api/shops/{$this->shop->slug}/reviews")
        ->assertOk()
        ->assertJsonPath('summary.count', 2)
        ->assertJsonPath('summary.average', fn ($v) => (float) $v === 4.0) // JSON sends 4.0 as 4
        ->assertJsonPath('summary.stars.5', 1)
        ->assertJsonPath('data.0.service.trade', 'Barber')
        ->assertJsonPath('data.0.reviewer.name', 'Bisi O.');

    $this->getJson("/api/shops/{$this->shop->slug}")
        ->assertJsonPath('shop.serviceReviews.summary.count', 2)
        ->assertJsonCount(2, 'shop.serviceReviews.latest');

    // They also count on the owner's profile reviews.
    $this->getJson("/api/users/{$this->maker->id}/reviews")
        ->assertJsonPath('summary.count', 2)
        ->assertJsonPath('data.1.service.trade', 'Barber');
});
