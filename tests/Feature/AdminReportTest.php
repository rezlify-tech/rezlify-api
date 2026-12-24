<?php

use App\Enums\ListingStatus;
use App\Enums\UserStatus;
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
    $this->mod = User::factory()->create(['role' => 'moderator']);
});

/** Three different people report the ad. */
function reportAdThreeTimes(Listing $ad): void
{
    foreach (range(1, 3) as $_) {
        Sanctum::actingAs(User::factory()->create());
        test()->postJson('/api/reports', ['type' => 'listing', 'id' => $ad->id, 'reason' => 'scam', 'details' => 'Wants a deposit'])->assertCreated();
    }
}

it('groups reports by what was reported, most-reported first', function () {
    reportAdThreeTimes($this->ad);
    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/reports', ['type' => 'user', 'id' => $this->seller->id, 'reason' => 'offensive', 'details' => 'Rude'])->assertCreated();

    Sanctum::actingAs($this->mod);
    $this->getJson('/api/admin/reports')
        ->assertOk()
        ->assertJsonPath('counts.open', 2)
        ->assertJsonPath('data.0.type', 'listing')
        ->assertJsonPath('data.0.count', 3)
        ->assertJsonPath('data.0.target.title', $this->ad->title)
        ->assertJsonPath('data.0.target.owner.name', $this->seller->name)
        ->assertJsonCount(3, 'data.0.reports')
        ->assertJsonPath('data.1.type', 'user');

    $this->getJson('/api/admin/reports?type=user')->assertJsonCount(1, 'data');
});

it('dismissing puts a hidden ad back up and closes every report on it', function () {
    reportAdThreeTimes($this->ad);
    // Hidden before automatic hiding was removed.
    $this->ad->forceFill(['status' => ListingStatus::PendingReview, 'risk_flags' => [['code' => 'reported', 'label' => 'Reported by 3 people.']]])->save();

    Sanctum::actingAs($this->mod);
    $this->postJson('/api/admin/reports/resolve', ['type' => 'listing', 'id' => $this->ad->id, 'action' => 'dismiss', 'note' => 'Checked, looks genuine'])->assertOk();

    expect($this->ad->fresh()->status)->toBe(ListingStatus::Active)
        ->and(Report::where('status', 'dismissed')->count())->toBe(3);

    $this->getJson('/api/admin/reports')->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/reports?status=closed')->assertJsonPath('data.0.reports.0.handledBy', $this->mod->name);

    // Can't be decided twice.
    $this->postJson('/api/admin/reports/resolve', ['type' => 'listing', 'id' => $this->ad->id, 'action' => 'dismiss', 'note' => 'Again'])->assertUnprocessable();
});

it('takes down a reported ad', function () {
    reportAdThreeTimes($this->ad);

    Sanctum::actingAs($this->mod);
    $this->postJson('/api/admin/reports/resolve', ['type' => 'listing', 'id' => $this->ad->id, 'action' => 'remove_listing', 'note' => 'Confirmed scam'])->assertOk();

    expect($this->ad->fresh()->status)->toBe(ListingStatus::Removed)
        ->and(Report::where('status', 'actioned')->count())->toBe(3);
});

it('suspends the sender of a reported message, signs them out and pauses their ads', function () {
    $buyer = User::factory()->create();
    $conversation = Conversation::create(['listing_id' => $this->ad->id, 'buyer_id' => $buyer->id, 'seller_id' => $this->seller->id]);
    $conversation->messages()->create(['sender_id' => $buyer->id, 'type' => 'text', 'body' => 'Is it available?']);
    $bad = $conversation->messages()->create(['sender_id' => $this->seller->id, 'type' => 'text', 'body' => 'Pay deposit to my Opay first']);
    $this->seller->createToken('web');

    Sanctum::actingAs($buyer);
    $this->postJson('/api/reports', ['type' => 'message', 'id' => (string) $bad->id, 'reason' => 'scam'])->assertCreated();

    Sanctum::actingAs($this->mod);
    $this->getJson('/api/admin/reports')
        ->assertJsonPath('data.0.target.sender.name', $this->seller->name)
        ->assertJsonCount(2, 'data.0.target.context')
        ->assertJsonPath('data.0.target.context.1.isReported', true);

    $this->postJson('/api/admin/reports/resolve', ['type' => 'message', 'id' => (string) $bad->id, 'action' => 'suspend_user', 'note' => 'Off-platform payment'])->assertOk();

    $seller = $this->seller->fresh();
    expect($seller->status)->toBe(UserStatus::Suspended)
        ->and($seller->tokens()->count())->toBe(0)
        ->and(Listing::where('user_id', $seller->id)->where('status', ListingStatus::Active)->count())->toBe(0);
});

it('keeps the queue for staff only, and checks the action fits', function () {
    reportAdThreeTimes($this->ad);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/admin/reports')->assertNotFound();

    Sanctum::actingAs($this->mod);
    $this->postJson('/api/admin/reports/resolve', ['type' => 'listing', 'id' => $this->ad->id, 'action' => 'delete_message', 'note' => 'x x x'])->assertUnprocessable();
    $this->postJson('/api/admin/reports/resolve', ['type' => 'listing', 'id' => $this->ad->id, 'action' => 'dismiss'])->assertJsonValidationErrors(['note']);
});
