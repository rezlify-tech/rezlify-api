<?php

use App\Enums\ListingStatus;
use App\Enums\UserRole;
use App\Models\Listing;
use App\Models\ModerationLog;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.listings.disk' => 'public', 'rezlify.listings.approval' => 'smart']);
    Storage::fake('public');
});

function modAd(array $overrides = []): array
{
    return array_merge([
        'category' => 'mobile-phones',
        'title' => 'iPhone 13 Pro 256GB, clean',
        'description' => 'UK used iPhone 13 Pro, Face ID works, battery 88%, no repairs at all.',
        'condition' => 'foreign_used',
        'price' => '600000',
        'negotiable' => '1',
        'quantity' => '1',
        'state' => 'lagos',
        'city' => 'Ikeja',
        'delivery' => ['meetup'],
        'specs' => ['brand' => 'Apple', 'model' => 'iPhone 13 Pro', 'storage' => '256GB'],
        'photos' => [UploadedFile::fake()->image('front.jpg', 800, 1000)],
    ], $overrides);
}

function postAd(array $overrides = []): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/listings', modAd($overrides), ['Accept' => 'application/json']);
}

function staff(UserRole $role = UserRole::Moderator): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role])->save();

    return $user;
}

/* ------------------------------- risk checks ------------------------------- */

it('puts a clean ad live straight away in smart mode', function () {
    Sanctum::actingAs(User::factory()->create());

    postAd()->assertCreated()->assertJsonPath('data.status', 'active');
    expect(Listing::first()->risk_flags)->toBeNull();
});

it('holds an ad with a phone number for review', function () {
    Sanctum::actingAs(User::factory()->create());

    postAd(['description' => 'Clean iPhone 13 Pro, no issues. Call me on 0803 123 4567 for quick deal.'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_review');

    expect(collect(Listing::first()->risk_flags)->pluck('code'))->toContain('contact_info');
});

it('holds an ad that asks for payment outside Rezlify', function () {
    Sanctum::actingAs(User::factory()->create());

    postAd(['description' => 'Very clean phone. Pay to my Opay account 8123456789 before delivery please.'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_review');

    expect(collect(Listing::first()->risk_flags)->pluck('code'))->toContain('off_platform_payment');
});

it('holds a suspiciously cheap ad', function () {
    config(['rezlify.listings.approval' => 'auto']);
    Sanctum::actingAs(User::factory()->create());
    foreach (range(1, 5) as $i) {
        postAd(['title' => "iPhone 13 Pro 256GB number {$i}"])->assertCreated();
    }

    config(['rezlify.listings.approval' => 'smart']);
    Sanctum::actingAs(User::factory()->create());

    postAd(['title' => 'iPhone 13 Pro 256GB urgent sale', 'price' => '120000'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_review');

    $flags = collect(Listing::where('title', 'iPhone 13 Pro 256GB urgent sale')->first()->risk_flags);
    expect($flags->pluck('code'))->toContain('price_too_low');
});

it('holds a new account posting many ads at once', function () {
    Sanctum::actingAs(User::factory()->create());

    foreach (range(1, 3) as $i) {
        postAd(['title' => "Clean iPhone 13 Pro {$i}"])->assertJsonPath('data.status', 'active');
    }

    postAd(['title' => 'Clean iPhone 13 Pro 4'])->assertJsonPath('data.status', 'pending_review');
    expect(collect(Listing::where('title', 'Clean iPhone 13 Pro 4')->first()->risk_flags)->pluck('code'))
        ->toContain('new_account_burst');
});

/* ------------------------------- moderation -------------------------------- */

it('hides the moderation area from normal users', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/admin/listings')->assertNotFound();
});

it('lets a moderator approve an ad', function () {
    config(['rezlify.listings.approval' => 'manual']);
    Sanctum::actingAs(User::factory()->create());
    $id = postAd()->json('data.id');

    Sanctum::actingAs($mod = staff());

    $this->getJson('/api/admin/listings')
        ->assertOk()
        ->assertJsonPath('counts.pending', 1)
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.seller.totalListings', 1)
        ->assertJsonStructure(['reasons' => [['code', 'text']]]);

    $this->postJson("/api/admin/listings/{$id}/approve")->assertOk()->assertJsonPath('status', 'active');

    $listing = Listing::find($id);
    expect($listing->status)->toBe(ListingStatus::Active)
        ->and($listing->published_at)->not->toBeNull()
        ->and($listing->reviewed_by)->toBe($mod->id);

    // Already handled: a second click doesn't do anything.
    $this->postJson("/api/admin/listings/{$id}/reject", ['reason_code' => 'poor_photos'])->assertUnprocessable();
});

it('lets a moderator reject an ad with a reason the seller can see', function () {
    config(['rezlify.listings.approval' => 'manual']);
    Sanctum::actingAs($seller = User::factory()->create());
    $id = postAd()->json('data.id');

    Sanctum::actingAs(staff());

    $this->postJson("/api/admin/listings/{$id}/reject")->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    $this->postJson("/api/admin/listings/{$id}/reject", ['reason_code' => 'poor_photos', 'reason' => 'The photo is blurry.'])
        ->assertOk();

    Sanctum::actingAs($seller);
    $this->getJson('/api/me/listings?tab=pending')
        ->assertJsonPath('data.0.status', 'rejected')
        ->assertJsonPath('data.0.rejectionReason', 'Please add clear photos of the actual item. The photo is blurry.');
});

it('lets a moderator take down a live ad and keeps a history', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = postAd()->json('data.id');

    Sanctum::actingAs(staff(UserRole::Admin));

    $this->postJson("/api/admin/listings/{$id}/remove", ['reason_code' => 'prohibited_item'])->assertOk();
    $this->getJson('/api/listings')->assertJsonPath('meta.total', 0);

    $this->postJson("/api/admin/listings/{$id}/approve")->assertOk(); // restore

    $this->getJson("/api/admin/listings/{$id}/history")
        ->assertOk()
        ->assertJsonPath('data.0.action', 'approved')
        ->assertJsonPath('data.1.action', 'removed');

    expect(ModerationLog::count())->toBe(2);
});

it('sets roles from the command line', function () {
    $user = User::factory()->create(['email' => 'olu@example.com']);

    $this->artisan('rezlify:staff', ['email' => 'olu@example.com', '--role' => 'admin'])->assertSuccessful();
    expect($user->fresh()->role)->toBe(UserRole::Admin);

    $this->artisan('rezlify:staff', ['email' => 'nobody@example.com'])->assertFailed();
});
