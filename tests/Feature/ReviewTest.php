<?php

use App\Models\Listing;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create(['name' => 'Chidi Okafor']);
});

/** Buyer orders, pays and confirms. Returns the order id; leaves the buyer signed in. */
function reviewableOrder(bool $complete = true): string
{
    Sanctum::actingAs(test()->buyer);
    $id = test()->postJson('/api/orders', ['listing_id' => test()->iphone->id, 'delivery_method' => 'meetup'])->json('data.id');
    test()->postJson("/api/orders/{$id}/simulate-payment")->assertOk();
    if ($complete) {
        test()->postJson("/api/orders/{$id}/confirm")->assertJsonPath('data.status', 'released');
    }

    return $id;
}

it('lets the buyer rate the seller once the order is complete', function () {
    $paidOnly = reviewableOrder(complete: false);
    $this->postJson("/api/orders/{$paidOnly}/review", ['rating' => 5])->assertUnprocessable();

    $this->postJson("/api/orders/{$paidOnly}/confirm")->assertOk();
    $this->getJson("/api/orders/{$paidOnly}")->assertJsonPath('data.actions.review', true);

    $this->postJson("/api/orders/{$paidOnly}/review", ['rating' => 4, 'comment' => '  Exactly as described. Fast meetup.  '])
        ->assertCreated()
        ->assertJsonPath('data.rating', 4)
        ->assertJsonPath('data.comment', 'Exactly as described. Fast meetup.')
        ->assertJsonPath('data.reviewer.name', 'Chidi O.');

    $seller = $this->seller->fresh();
    expect((int) $seller->rating_count)->toBe(1)->and((float) $seller->rating_avg)->toBe(4.0);

    $this->getJson("/api/orders/{$paidOnly}")->assertJsonPath('data.review.rating', 4);
});

it('updates the same review instead of adding another, for 7 days', function () {
    $id = reviewableOrder();

    $this->postJson("/api/orders/{$id}/review", ['rating' => 2])->assertCreated();
    $this->postJson("/api/orders/{$id}/review", ['rating' => 5, 'comment' => 'Sorted it out, great seller.'])->assertOk();

    expect(Review::count())->toBe(1)
        ->and((float) $this->seller->fresh()->rating_avg)->toBe(5.0);

    $this->travel(8)->days();
    $this->postJson("/api/orders/{$id}/review", ['rating' => 1])->assertUnprocessable();
    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.actions.review', false);
});

it('only lets the buyer review, and checks the stars', function () {
    $id = reviewableOrder();

    $this->postJson("/api/orders/{$id}/review", ['rating' => 6])->assertJsonValidationErrors(['rating']);

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/review", ['rating' => 5])->assertNotFound();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/orders/{$id}/review", ['rating' => 5])->assertNotFound();
});

it('lets the seller reply once', function () {
    $id = reviewableOrder();
    $reviewId = $this->postJson("/api/orders/{$id}/review", ['rating' => 3, 'comment' => 'Came late.'])->json('data.id');

    // Not the buyer.
    $this->postJson("/api/reviews/{$reviewId}/reply", ['reply' => 'Hello'])->assertNotFound();

    Sanctum::actingAs($this->seller);
    $this->getJson("/api/orders/{$id}")->assertJsonPath('data.actions.replyToReview', true);
    $this->postJson("/api/reviews/{$reviewId}/reply", ['reply' => 'Sorry, traffic on the expressway.'])
        ->assertOk()
        ->assertJsonPath('data.reply', 'Sorry, traffic on the expressway.');
    $this->postJson("/api/reviews/{$reviewId}/reply", ['reply' => 'Again'])->assertUnprocessable();
});

it('shows anyone a seller\'s reviews with a star breakdown', function () {
    $id = reviewableOrder();
    $this->postJson("/api/orders/{$id}/review", ['rating' => 5, 'comment' => 'Great phone.'])->assertCreated();

    app('auth')->forgetGuards();
    $this->getJson("/api/users/{$this->seller->id}/reviews")
        ->assertOk()
        ->assertJsonPath('summary.count', 1)
        ->assertJsonPath('summary.stars.5', 1)
        ->assertJsonPath('summary.stars.1', 0)
        ->assertJsonPath('data.0.comment', 'Great phone.')
        ->assertJsonPath('data.0.item.title', $this->iphone->title);
});
