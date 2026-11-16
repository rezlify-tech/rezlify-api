<?php

use App\Enums\ListingStatus;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->ad = Listing::where('status', ListingStatus::Active)->first();
    $this->seller = $this->ad->user;
    $this->me = User::factory()->create();
    Sanctum::actingAs($this->me);
});

it('reports an ad, and reporting again updates the same report', function () {
    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'scam', 'details' => 'Asked me to pay a deposit first.'])
        ->assertCreated()
        ->assertJsonPath('message', fn ($m) => str_contains($m, "won't tell them"));

    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'fake_item'])->assertOk();

    expect(Report::count())->toBe(1)
        ->and(Report::first()->reason->value)->toBe('fake_item')
        ->and(Report::first()->details)->toBe('Asked me to pay a deposit first.');
});

it('hides an ad once three different people report it', function () {
    foreach (range(1, 2) as $_) {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'scam'])->assertCreated();
    }
    expect($this->ad->fresh()->status)->toBe(ListingStatus::Active);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'scam'])->assertCreated();

    $ad = $this->ad->fresh();
    expect($ad->status)->toBe(ListingStatus::PendingReview)
        ->and(collect($ad->risk_flags)->pluck('code'))->toContain('reported');

    app('auth')->forgetGuards();
    $this->getJson("/api/listings/{$ad->id}")->assertNotFound();
});

it('reports a person, but not yourself or your own ad', function () {
    $this->postJson('/api/reports', ['type' => 'user', 'id' => $this->seller->id, 'reason' => 'offensive', 'details' => 'Insulted me in chat.'])->assertCreated();
    $this->postJson('/api/reports', ['type' => 'user', 'id' => $this->me->id, 'reason' => 'scam'])->assertUnprocessable();

    Sanctum::actingAs($this->seller);
    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'scam'])->assertUnprocessable();
});

it('reports a chat message only from your own chats', function () {
    $conversation = Conversation::create(['listing_id' => $this->ad->id, 'buyer_id' => $this->me->id, 'seller_id' => $this->seller->id]);
    $theirs = $conversation->messages()->create(['sender_id' => $this->seller->id, 'type' => 'text', 'body' => 'Pay to my Opay first']);
    $mine = $conversation->messages()->create(['sender_id' => $this->me->id, 'type' => 'text', 'body' => 'Hi']);

    $this->postJson('/api/reports', ['type' => 'message', 'id' => (string) $theirs->id, 'reason' => 'scam'])->assertCreated();
    $this->postJson('/api/reports', ['type' => 'message', 'id' => (string) $mine->id, 'reason' => 'scam'])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/reports', ['type' => 'message', 'id' => (string) $theirs->id, 'reason' => 'scam'])->assertNotFound();
});

it('needs a reason, and details when the reason is "other"', function () {
    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id])->assertJsonValidationErrors(['reason']);
    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'other'])->assertUnprocessable();

    app('auth')->forgetGuards();
    $this->postJson('/api/reports', ['type' => 'listing', 'id' => $this->ad->id, 'reason' => 'scam'])->assertUnauthorized();
});
