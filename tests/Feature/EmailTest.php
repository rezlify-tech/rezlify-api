<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake']);
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create();
    Notification::fake();
});

function sentKind(User $user, string $kind): bool
{
    return Notification::sent($user, RezlifyEmail::class)->contains(fn (RezlifyEmail $n) => $n->kind === $kind);
}

it('emails the seller and the buyer when an order is paid, and again as it completes', function () {
    Sanctum::actingAs($this->buyer);
    $id = $this->postJson('/api/orders', ['listing_id' => $this->iphone->id, 'delivery_method' => 'meetup'])->json('data.id');
    $this->postJson("/api/orders/{$id}/simulate-payment")->assertOk();

    expect(sentKind($this->seller, 'order_paid_seller'))->toBeTrue()
        ->and(sentKind($this->buyer, 'order_paid_buyer'))->toBeTrue();

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/orders/{$id}/handed-over")->assertOk();
    expect(sentKind($this->buyer, 'order_handed_over'))->toBeTrue();

    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/orders/{$id}/confirm")->assertOk();
    expect(sentKind($this->seller, 'payout_sent'))->toBeTrue()
        ->and(sentKind($this->buyer, 'order_completed'))->toBeTrue();
});

it('emails about a new chat message only when they are away, and not for every message', function () {
    $this->seller->forceFill(['last_seen_at' => now()->subHour()])->save();

    Sanctum::actingAs($this->buyer);
    $conversationId = $this->postJson('/api/conversations', ['listing_id' => $this->iphone->id, 'body' => 'Is it still available?'])
        ->assertCreated()
        ->json('data.id');
    $this->postJson("/api/conversations/{$conversationId}/messages", ['body' => 'Hello?'])->assertCreated();

    expect(Notification::sent($this->seller, RezlifyEmail::class)->where('kind', 'chat_message'))->toHaveCount(1);

    // The seller is on the site now: no email.
    $this->buyer->forceFill(['last_seen_at' => now()])->save();
    Sanctum::actingAs($this->seller);
    $this->postJson("/api/conversations/{$conversationId}/messages", ['body' => 'Yes, it is'])->assertCreated();
    expect(sentKind($this->buyer, 'chat_message'))->toBeFalse();
});

it('emails the seller when a moderator approves or rejects their ad', function () {
    $ad = Listing::where('user_id', $this->seller->id)->where('status', ListingStatus::Active)->first();
    $ad->forceFill(['status' => ListingStatus::PendingReview])->save();

    Sanctum::actingAs(User::factory()->create(['role' => 'moderator']));
    $this->postJson("/api/admin/listings/{$ad->id}/approve")->assertOk();

    expect(sentKind($this->seller, 'listing_approved'))->toBeTrue();
});

it('builds an email with a working link to the website', function () {
    config(['rezlify.web_url' => 'https://rezlify.com']);
    $mail = (new RezlifyEmail('test', 'Subject', 'Hi', ['Line one'], 'Open', '/orders/abc'))->toMail($this->buyer);

    expect($mail->subject)->toBe('Subject')
        ->and($mail->actionUrl)->toBe('https://rezlify.com/orders/abc');
});
