<?php

use App\Models\IdentityVerification;
use App\Models\Listing;
use App\Models\User;
use App\Services\Identity\DojahProvider;
use App\Support\NameMatcher;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Enums\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'rezlify.verification.open' => true,
        'rezlify.verification.provider' => 'fake',
        'rezlify.verification.fake_first_name' => 'Ada',
        'rezlify.verification.fake_last_name' => 'Okafor',
        'rezlify.verification.fake_liveness_score' => 95,
    ]);
    Notification::fake();
    Storage::fake('local');
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
});

/** Our team approves the latest check waiting for review, then signs back in as $as. */
function approveCheck(User $as): void
{
    $staff = User::factory()->create();
    $staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($staff->fresh());
    $id = IdentityVerification::where('status', 'pending')->latest('id')->value('id');
    test()->postJson("/api/admin/verifications/{$id}/approve")->assertOk();
    Sanctum::actingAs($as->fresh());
}

function identity(array $overrides = []): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/verification/identity', array_merge([
        'type' => 'bvn',
        'number' => '22212345678',
        'selfie' => UploadedFile::fake()->image('selfie.jpg', 480, 640),
        'consent' => '1',
    ], $overrides), ['Accept' => 'application/json']);
}

it('verifies a seller in two steps and turns on the badge', function () {
    $this->getJson('/api/verification')->assertOk()->assertJsonPath('data.isVerified', false);

    identity()->assertOk()
        ->assertJsonPath('data.identity.status', 'pending') // passed the automatic checks; our team looks next
        ->assertJsonPath('data.identity.last4', '5678')
        ->assertJsonPath('data.identity.name', 'Ada Okafor')
        ->assertJsonPath('data.isVerified', false);

    // We keep only the last 4 digits and a fingerprint, never the number.
    $check = IdentityVerification::first();
    expect($check->id_hash)->not->toContain('22212345678')
        ->and(json_encode($check->toArray()))->not->toContain('22212345678');

    $this->postJson('/api/verification/account/lookup', ['bank_code' => '058', 'account_number' => '0123456789'])
        ->assertOk()
        ->assertJsonPath('accountName', 'OKAFOR ADA')
        ->assertJsonPath('matches', true);

    // The bank account can be added while our team checks.
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123456789'])
        ->assertOk()
        ->assertJsonPath('data.isVerified', false)
        ->assertJsonPath('data.payoutAccount.bankName', 'Guaranty Trust Bank')
        ->assertJsonPath('data.payoutAccount.last4', '6789');

    approveCheck($this->user);
    $this->getJson('/api/verification')
        ->assertJsonPath('data.identity.status', 'approved')
        ->assertJsonPath('data.isVerified', true);

    $this->user->refresh();
    expect($this->user->isVerified())->toBeTrue()
        ->and($this->user->canReceivePayments())->toBeTrue();
});

it('turns on Buy now for a verified seller\'s ads', function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $femi = User::where('email', 'femi@rezlify.test')->first(); // unverified demo seller
    $ps5 = Listing::where('title', 'like', 'PS5%')->first();

    $this->getJson("/api/listings/{$ps5->id}")->assertJsonPath('data.canBuyNow', false);

    config(['rezlify.verification.fake_first_name' => 'Femi', 'rezlify.verification.fake_last_name' => 'Oyelaran']);
    Sanctum::actingAs($femi);
    identity(['number' => '22298765432'])->assertOk();
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123456789'])->assertOk();
    approveCheck($femi);

    app('auth')->forgetGuards();
    $this->getJson("/api/listings/{$ps5->id}")->assertJsonPath('data.canBuyNow', true);
});

it('rejects a selfie that does not match, and an unknown number', function () {
    identity(['number' => '22212341111'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, "selfie didn't match"));
    identity(['number' => '22212340000'])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, "couldn't find"));

    $this->getJson('/api/verification')
        ->assertJsonPath('data.identity.status', 'rejected')
        ->assertJsonPath('data.isVerified', false);
});

it('rejects a selfie that is not a live person', function () {
    config(['rezlify.verification.fake_liveness_score' => 30]);

    identity()->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, "couldn't confirm a live selfie"));

    $check = IdentityVerification::first();
    expect($check->status->value)->toBe('rejected')
        ->and($check->liveness_score)->toBe(30.0);
});

it('refuses a bank account in someone else\'s name', function () {
    identity()->assertOk();

    $this->postJson('/api/verification/account/lookup', ['bank_code' => '058', 'account_number' => '0123459999'])
        ->assertJsonPath('matches', false);

    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123459999'])
        ->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'must be in your own name'));
});

it('needs identity before a bank account, and a real bank and number', function () {
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123456789'])->assertUnprocessable();

    identity()->assertOk();
    $this->postJson('/api/verification/account', ['bank_code' => 'XXX', 'account_number' => '0123456789'])->assertUnprocessable();
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '123'])->assertJsonValidationErrors(['account_number']);
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123450000'])->assertUnprocessable();
});

it('stops one BVN being used on two accounts', function () {
    identity()->assertOk();

    Sanctum::actingAs(User::factory()->create());
    identity()->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'already linked to another'));
});

it('asks for consent and an 11-digit BVN, and takes BVN only', function () {
    identity(['consent' => null, 'number' => '123'])->assertUnprocessable()->assertJsonValidationErrors(['consent', 'number']);
    identity(['type' => 'nin'])->assertUnprocessable()->assertJsonValidationErrors(['type']);
});

it('matches names the way banks write them', function () {
    expect(NameMatcher::matches('OKAFOR ADA CHIOMA', 'Ada', 'Okafor'))->toBeTrue()
        ->and(NameMatcher::matches('Mrs. Ada C. Okafor', 'ADA', 'OKAFOR'))->toBeTrue()
        ->and(NameMatcher::matches('OLUWASEUN ADEBAYO', 'Oluwasheun', 'Adebayo'))->toBeTrue()
        ->and(NameMatcher::matches('ADA NWOSU', 'Ada', 'Okafor'))->toBeFalse()
        ->and(NameMatcher::matches('ADAEZE OKAFOR', 'Ada', 'Okafor'))->toBeFalse()
        ->and(NameMatcher::matches('OKAFOR VENTURES', 'Ada', 'Okafor'))->toBeFalse();
});

it('reads Dojah responses', function () {
    config(['services.dojah.base_url' => 'https://sandbox.dojah.io', 'services.dojah.app_id' => 'app', 'services.dojah.secret_key' => 'key']);
    Http::fake([
        'sandbox.dojah.io/api/v1/kyc/bvn/verify' => Http::response(['entity' => [
            'first_name' => 'ADA', 'last_name' => 'OKAFOR', 'middle_name' => 'CHIOMA',
            'selfie_verification' => ['confidence_value' => 98.1, 'match' => true],
        ]]),
        'sandbox.dojah.io/api/v1/general/account*' => Http::response(['entity' => ['account_name' => 'OKAFOR ADA CHIOMA', 'account_number' => '0123456789']]),
        'sandbox.dojah.io/api/v1/general/banks' => Http::response(['entity' => [['name' => 'Zenith Bank', 'code' => '057'], ['name' => 'Access Bank', 'code' => '044']]]),
        'sandbox.dojah.io/api/v1/ml/liveness' => Http::response(['entity' => [
            'liveness' => ['liveness_check' => true, 'liveness_probability' => 96.4],
            'face' => ['face_detected' => true],
        ]]),
    ]);

    $dojah = new DojahProvider;
    $r = $dojah->verifyWithSelfie('bvn', '22212345678', 'abc');

    expect($r->found)->toBeTrue()
        ->and($r->selfieMatched)->toBeTrue()
        ->and($r->selfieScore)->toBe(98.1)
        ->and($r->fullName())->toBe('ADA CHIOMA OKAFOR')
        ->and($dojah->accountName('057', '0123456789'))->toBe('OKAFOR ADA CHIOMA')
        ->and($dojah->banks()[0]['name'])->toBe('Access Bank');

    $live = $dojah->liveness('abc');
    expect($live->passed)->toBeTrue()
        ->and($live->faceDetected)->toBeTrue()
        ->and($live->score)->toBe(96.4);

    Http::assertSent(fn ($req) => $req->hasHeader('AppId', 'app') && $req->hasHeader('Authorization', 'key'));
});

it('turns people away politely while an admin has verification paused', function () {
    \App\Models\Setting::set('seller_verification', 'paused');

    $this->getJson('/api/features')->assertOk()->assertJsonPath('verification', false);
    $this->getJson('/api/verification')->assertOk()->assertJsonPath('data.isOpen', false);

    $this->postJson('/api/verification/account/lookup', ['bank_code' => '058', 'account_number' => '0123456789'])
        ->assertStatus(503)
        ->assertJsonPath('message', 'Seller verification is coming soon. Our developers are working on it.');

    identity()->assertStatus(503);
    $this->postJson('/api/verification/account', ['bank_code' => '058', 'account_number' => '0123456789'])->assertStatus(503);

    // Switched back on: works again.
    \App\Models\Setting::set('seller_verification', 'open');
    $this->getJson('/api/features')->assertJsonPath('verification', true);
});
