<?php

use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

it('emails a reset link to the website, and answers the same for unknown emails', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->postJson('/api/auth/forgot-password', ['email' => 'Ada@Example.com'])->assertOk();
    $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com'])
        ->assertOk()
        ->assertJsonPath('message', fn ($m) => str_contains($m, "If there's an account"));

    Notification::assertSentTo($user, RezlifyEmail::class, fn (RezlifyEmail $n) => $n->kind === 'password_reset'
        && str_starts_with($n->actionPath, '/reset-password?token=')
        && str_contains($n->actionPath, 'email=ada%40example.com'));
});

it('resets the password once with a valid token, and signs out other devices', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);
    $user->createToken('old-phone');
    $token = Password::broker()->createToken($user);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'ada@example.com', 'password' => 'short'])
        ->assertJsonValidationErrors(['password']);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'ada@example.com', 'password' => 'NewPass123'])->assertOk();
    expect($user->tokens()->count())->toBe(0);

    $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'NewPass123'])->assertOk();

    // The link only works once.
    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'ada@example.com', 'password' => 'Another123'])->assertUnprocessable();
});
