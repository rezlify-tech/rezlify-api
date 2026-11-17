<?php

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
    Notification::fake();
});

/** The code from the last verification email this person got. */
function lastCode(User $user): string
{
    $email = Notification::sent($user, RezlifyEmail::class)->filter(fn ($n) => $n->kind === 'verify_email')->last();
    expect($email)->not->toBeNull();
    preg_match('/code=(\d{6})/', $email->actionPath, $m);

    return $m[1];
}

it('emails a code when someone signs up, and confirms the email with it', function () {
    $this->postJson('/api/auth/register', ['name' => 'Ada Obi', 'email' => 'ada@example.com', 'password' => 'Secret123'])
        ->assertCreated()
        ->assertJsonPath('user.emailVerified', false);

    $user = User::where('email', 'ada@example.com')->first();
    $code = lastCode($user);

    Sanctum::actingAs($user->fresh());
    $wrong = $code === '000000' ? '111111' : '000000';
    $this->postJson('/api/auth/email/verify', ['code' => $wrong])
        ->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, '4 tries left'));

    $this->postJson('/api/auth/email/verify', ['code' => $code])
        ->assertOk()
        ->assertJsonPath('data.emailVerified', true);
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('only the newest code works, and resending is limited', function () {
    $user = User::factory()->create(['email_verified_at' => null])->fresh();
    Sanctum::actingAs($user);

    $this->postJson('/api/auth/email/send')->assertOk();
    $first = lastCode($user);

    // Straight away again: wait a minute.
    $this->postJson('/api/auth/email/send')->assertStatus(429);

    $this->travel(61)->seconds();
    $this->postJson('/api/auth/email/send')->assertOk();
    $second = lastCode($user);

    if ($first !== $second) {
        $this->postJson('/api/auth/email/verify', ['code' => $first])->assertUnprocessable();
    }
    $this->postJson('/api/auth/email/verify', ['code' => $second])->assertOk();
});

it('codes expire after 30 minutes', function () {
    $user = User::factory()->create(['email_verified_at' => null])->fresh();
    Sanctum::actingAs($user);
    $this->postJson('/api/auth/email/send')->assertOk();
    $code = lastCode($user);

    $this->travel(31)->minutes();
    $this->postJson('/api/auth/email/verify', ['code' => $code])
        ->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'expired'));
});

it('needs a confirmed email to post ads, message sellers and use Buy now', function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $ad = Listing::where('title', 'like', 'iPhone 13%')->first();

    $user = User::factory()->create(['email_verified_at' => null])->fresh();
    Sanctum::actingAs($user);

    $this->postJson('/api/conversations', ['listing_id' => $ad->id, 'body' => 'Is it available?'])
        ->assertForbidden()
        ->assertJsonPath('code', 'email_unverified');
    $this->postJson('/api/orders', ['listing_id' => $ad->id, 'delivery_method' => 'meetup'])->assertJsonPath('code', 'email_unverified');
    $this->postJson('/api/listings', [])->assertJsonPath('code', 'email_unverified');

    // Browsing and saving still work.
    $this->getJson("/api/listings/{$ad->id}")->assertOk();
    $this->postJson("/api/listings/{$ad->id}/save")->assertOk();
});

it('says so when the email is already confirmed', function () {
    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->postJson('/api/auth/email/send')->assertOk()->assertJsonPath('verified', true);
});
