<?php

use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/** The 6-digit code in the latest admin sign-in email to this person. */
function adminCode(User $user): string
{
    $email = Notification::sent($user, RezlifyEmail::class)->filter(fn ($n) => $n->kind === 'admin_sign_in_code')->last();
    preg_match('/\b(\d{6})\b/', $email->subject, $m);

    return $m[1];
}

beforeEach(function () {
    Notification::fake();
    $this->staff = User::factory()->create(['role' => 'moderator', 'email' => 'mo@rezlify.test', 'password' => 'Secret123'])->fresh();
});

it('signs staff in with their password and an emailed code', function () {
    $challenge = $this->postJson('/api/admin-auth/login', ['email' => 'MO@rezlify.test', 'password' => 'Secret123'])
        ->assertOk()
        ->assertJsonPath('email', 'mo**@rezlify.test')
        ->json('challenge');

    $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => '12345'])->assertJsonValidationErrors('code');

    $res = $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => adminCode($this->staff)])
        ->assertOk()
        ->assertJsonPath('user.staff.role.name', 'Moderator');
    expect($res->json('token'))->toBeString();

    // A code works once.
    $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => adminCode($this->staff)])->assertJsonValidationErrors('code');

    // The session works on the admin API.
    $this->withToken($res->json('token'))->getJson('/api/admin/listings')->assertOk();
});

it('gives the same answer for wrong passwords and people who are not staff', function () {
    User::factory()->create(['email' => 'user@rezlify.test', 'password' => 'Secret123']);

    $this->postJson('/api/admin-auth/login', ['email' => 'mo@rezlify.test', 'password' => 'wrong'])
        ->assertJsonValidationErrors(['email' => "These details don't match a staff account."]);
    $this->postJson('/api/admin-auth/login', ['email' => 'user@rezlify.test', 'password' => 'Secret123'])
        ->assertJsonValidationErrors(['email' => "These details don't match a staff account."]);

    $this->staff->forceFill(['status' => 'suspended'])->save();
    $this->postJson('/api/admin-auth/login', ['email' => 'mo@rezlify.test', 'password' => 'Secret123'])->assertJsonValidationErrors('email');
    Notification::assertNothingSent();
});

it('ends the sign-in after 5 wrong codes, and limits resends', function () {
    $challenge = $this->postJson('/api/admin-auth/login', ['email' => 'mo@rezlify.test', 'password' => 'Secret123'])->json('challenge');
    $real = adminCode($this->staff);
    $wrong = $real === '000000' ? '111111' : '000000';

    $this->postJson('/api/admin-auth/resend', ['challenge' => $challenge])->assertJsonValidationErrors('code'); // too soon

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => $wrong])->assertUnprocessable();
    }
    $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => $real])
        ->assertJsonValidationErrors(['code' => 'This code has expired. Sign in again.']);
});

it('sends a new code after a minute, and the old one stops working', function () {
    $challenge = $this->postJson('/api/admin-auth/login', ['email' => 'mo@rezlify.test', 'password' => 'Secret123'])->json('challenge');
    $first = adminCode($this->staff);

    $this->travel(61)->seconds();
    $this->postJson('/api/admin-auth/resend', ['challenge' => $challenge])->assertOk();
    $second = adminCode($this->staff);

    if ($first !== $second) {
        $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => $first])->assertUnprocessable();
    }
    $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => $second])->assertOk();
});

it('only accepts admin-app sessions once two-step sign-in is required', function () {
    config(['rezlify.admin.require_2fa' => true]);

    // A normal website login (an everything-token) is turned away.
    $web = $this->staff->createToken('web', ['*'])->plainTextToken;
    $this->withToken($web)->getJson('/api/admin/listings')->assertUnauthorized();

    $challenge = $this->postJson('/api/admin-auth/login', ['email' => 'mo@rezlify.test', 'password' => 'Secret123'])->json('challenge');
    $token = $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => adminCode($this->staff)])->json('token');
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/admin/listings')->assertOk();

    // Signing out ends it.
    $this->withToken($token)->postJson('/api/admin-auth/logout')->assertOk();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/admin/listings')->assertUnauthorized();
});

it('shows each staff member only what is waiting in their own areas', function () {
    \Laravel\Sanctum\Sanctum::actingAs($this->staff);
    $this->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.role', 'Moderator')
        ->assertJsonPath('data.waiting.verifications', 0)
        ->assertJsonMissingPath('data.waiting.payments'); // Moderators don't confirm payments
});
