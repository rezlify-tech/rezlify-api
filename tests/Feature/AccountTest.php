<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public', 'rezlify.payments.provider' => 'fake']);
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    $this->me = User::factory()->create(['name' => 'Ada Obi', 'password' => 'Secret123'])->fresh();
    Sanctum::actingAs($this->me);
});

it('updates the profile, location and phone', function () {
    $this->patchJson('/api/me/profile', ['name' => 'Ada N. Obi', 'phone' => '0803 123 4567', 'bio' => 'Gadgets in Akure.', 'state' => 'ondo', 'city' => 'Akure'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Ada N. Obi')
        ->assertJsonPath('data.phone', '+2348031234567')
        ->assertJsonPath('data.bio', 'Gadgets in Akure.')
        ->assertJsonPath('data.state', 'ondo')
        ->assertJsonPath('data.city', 'Akure');

    $this->patchJson('/api/me/profile', ['name' => 'Ada', 'phone' => '12345'])->assertJsonValidationErrors(['phone']);
    $this->patchJson('/api/me/profile', ['name' => 'Ada', 'state' => 'ondo', 'city' => 'Ikeja'])->assertUnprocessable();
});

it("doesn't let a verified seller change their name", function () {
    $this->me->forceFill(['verified_at' => now()])->save();

    $this->patchJson('/api/me/profile', ['name' => 'Someone Else'])->assertUnprocessable();
    $this->patchJson('/api/me/profile', ['name' => 'Ada Obi', 'bio' => 'Hi'])->assertOk();
});

it('uploads and removes a profile photo, which shows on the public profile', function () {
    $url = $this->patchJson('/api/me/profile', ['name' => 'Ada Obi'])->json('data.avatarUrl');
    expect($url)->toBeNull();

    $res = $this->post('/api/me/avatar', ['photo' => UploadedFile::fake()->image('me.jpg', 900, 900)], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.hasUploadedAvatar', true);
    $path = $this->me->fresh()->avatar_path;
    Storage::disk('public')->assertExists($path);
    expect($res->json('data.avatarUrl'))->toContain('avatars/');

    $this->getJson("/api/users/{$this->me->id}")->assertJsonPath('seller.avatarUrl', $res->json('data.avatarUrl'));

    $this->deleteJson('/api/me/avatar')->assertOk()->assertJsonPath('data.avatarUrl', null);
    Storage::disk('public')->assertMissing($path);
});

it('changes the password with the current one, and lets Google users set one', function () {
    $this->postJson('/api/me/password', ['current_password' => 'wrong', 'password' => 'NewPass123'])->assertUnprocessable();
    $this->postJson('/api/me/password', ['current_password' => 'Secret123', 'password' => 'NewPass123'])->assertOk();
    expect(Hash::check('NewPass123', $this->me->fresh()->password))->toBeTrue();

    $google = User::factory()->create()->fresh();
    $google->forceFill(['password' => null, 'google_id' => 'g-1'])->save();
    Sanctum::actingAs($google);
    $this->postJson('/api/me/password', ['password' => 'FirstPass1'])->assertOk();
    expect($google->fresh()->password)->not->toBeNull();
});

it('turns chat emails off', function () {
    $this->patchJson('/api/me/notifications', ['email_chat' => false])->assertOk()->assertJsonPath('data.emailChat', false);
    expect($this->me->fresh()->email_chat_notifications)->toBeFalse();
});

it('closes the account: wipes details, takes ads down, keeps it out of sign-in', function () {
    $this->seed(DemoListingSeeder::class);
    $ad = Listing::where('status', ListingStatus::Active)->first();
    $ad->forceFill(['user_id' => $this->me->id])->save();

    // Noted first: closing the account changes the signed-in user object too.
    $email = $this->me->email;

    $this->deleteJson('/api/me', ['password' => 'wrong'])->assertUnprocessable();
    $this->deleteJson('/api/me', ['password' => 'Secret123'])->assertOk();

    $gone = User::withTrashed()->find($this->me->id);
    expect($gone->trashed())->toBeTrue()
        ->and($gone->name)->toBe('Deleted user')
        ->and($gone->email)->not->toBe($email)
        ->and(User::where('email', $email)->exists())->toBeFalse()
        ->and(Listing::find($ad->id))->toBeNull();

    app('auth')->forgetGuards();
    $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'Secret123'])->assertUnprocessable();
});

it("won't close an account with an order in progress", function () {
    $this->seed(DemoListingSeeder::class);
    $iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->postJson('/api/orders', ['listing_id' => $iphone->id, 'delivery_method' => 'meetup'])->assertCreated();

    $this->deleteJson('/api/me', ['password' => 'Secret123'])
        ->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'order in progress'));
});
