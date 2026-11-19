<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\IdentityVerification;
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

/** BVN + live selfie, as the signed-in user. */
function sendBvn(): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/verification/identity', [
        'number' => '22212345678',
        'selfie' => UploadedFile::fake()->image('selfie.jpg', 480, 640),
        'consent' => '1',
    ], ['Accept' => 'application/json']);
}

beforeEach(function () {
    config([
        'rezlify.verification.open' => true,
        'rezlify.verification.provider' => 'fake',
        'rezlify.verification.fake_first_name' => 'Ada',
        'rezlify.verification.fake_last_name' => 'Okafor',
        'rezlify.verification.fake_liveness_score' => 95,
        'rezlify.listings.disk' => 'public',
    ]);
    Notification::fake();
    Storage::fake('local');
    Storage::fake('public');

    $this->user = User::factory()->create(['name' => 'Ada Okafor'])->fresh();
    $this->staff = User::factory()->create();
    $this->staff->forceFill(['role' => UserRole::Moderator])->save();
    $this->staff = $this->staff->fresh();
});

it('keeps the selfie privately and waits for our team after the automatic checks pass', function () {
    Sanctum::actingAs($this->user);
    sendBvn()->assertOk()->assertJsonPath('data.identity.status', 'pending');

    $check = IdentityVerification::first();
    expect($check->selfie_path)->toStartWith("selfies/{$this->user->id}/");
    Storage::disk('local')->assertExists($check->selfie_path);
    Storage::disk('public')->assertMissing($check->selfie_path);
    expect($check->toArray())->not->toHaveKey('selfie_path');

    // Can't send again while it's being checked.
    sendBvn()->assertStatus(409);
});

it('shows staff the queue and the selfie, and only staff', function () {
    Sanctum::actingAs($this->user);
    sendBvn()->assertOk();
    $id = IdentityVerification::first()->id;

    $this->getJson('/api/admin/verifications')->assertNotFound();
    $this->get("/api/admin/verifications/{$id}/selfie")->assertNotFound();

    Sanctum::actingAs($this->staff);
    $this->getJson('/api/admin/verifications')
        ->assertOk()
        ->assertJsonPath('meta.counts.pending', 1)
        ->assertJsonPath('data.0.user.name', 'Ada Okafor')
        ->assertJsonPath('data.0.nameOnBvn', 'Ada Okafor')
        ->assertJsonPath('data.0.bvnLast4', '5678')
        ->assertJsonPath('data.0.hasSelfie', true);
    $this->get("/api/admin/verifications/{$id}/selfie")->assertOk();
});

it('approves: the badge turns on, and a business gets the selfie as its profile picture', function () {
    $this->seed(StateCitySeeder::class);
    $ondo = State::where('slug', 'ondo')->first();
    $shop = new Shop([
        'name' => 'Ada Styles',
        'description' => 'Native wears.',
        'kind' => 'artisan',
        'trade' => 'tailor',
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '1 Main Road',
    ]);
    $shop->user_id = $this->user->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    Sanctum::actingAs($this->user);
    sendBvn()->assertOk()->assertJsonPath('data.hasBusiness', true);
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123456789'])->assertOk();
    expect($this->user->fresh()->isVerified())->toBeFalse();

    Sanctum::actingAs($this->staff);
    $id = IdentityVerification::first()->id;
    $this->postJson("/api/admin/verifications/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson("/api/admin/verifications/{$id}/approve")->assertStatus(409);

    expect($this->user->fresh()->isVerified())->toBeTrue()
        ->and($this->user->fresh()->canReceivePayments())->toBeTrue();
    $logo = $shop->fresh()->logo_path;
    expect($logo)->toStartWith("shops/{$shop->id}/profile-");
    Storage::disk('public')->assertExists($logo);
    Notification::assertSentTo($this->user, RezlifyEmail::class, fn ($n) => $n->kind === 'verification_approved');

    $this->getJson("/api/shops/{$shop->slug}")->assertJsonPath('shop.profilePhotoUrl', fn ($url) => is_string($url) && str_contains($url, 'profile-'));
});

it('turns down with a reason, deletes the selfie, and lets them try again', function () {
    Sanctum::actingAs($this->user);
    sendBvn()->assertOk();
    $check = IdentityVerification::first();

    Sanctum::actingAs($this->staff);
    $this->postJson("/api/admin/verifications/{$check->id}/reject", ['reason' => 'x'])->assertUnprocessable();
    $this->postJson("/api/admin/verifications/{$check->id}/reject", ['reason' => 'The selfie is too dark to see your face.'])->assertOk();

    Storage::disk('local')->assertMissing($check->selfie_path);
    expect($check->fresh()->selfie_path)->toBeNull();
    Notification::assertSentTo($this->user, RezlifyEmail::class, fn ($n) => $n->kind === 'verification_rejected');

    Sanctum::actingAs($this->user);
    $this->getJson('/api/verification')
        ->assertJsonPath('data.identity.status', 'rejected')
        ->assertJsonPath('data.identity.reason', 'The selfie is too dark to see your face.');
    sendBvn()->assertOk()->assertJsonPath('data.identity.status', 'pending'); // their own BVN again is fine

    Sanctum::actingAs($this->staff);
    $this->getJson('/api/admin/verifications?status=rejected')->assertJsonCount(1, 'data');
});
