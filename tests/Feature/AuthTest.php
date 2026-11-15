<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function googleClaims(array $overrides = []): array
{
    return array_merge([
        'aud' => 'test-client-id.apps.googleusercontent.com',
        'iss' => 'https://accounts.google.com',
        'exp' => (string) (now()->timestamp + 3600),
        'sub' => '1098765432100',
        'email' => 'ada@gmail.com',
        'email_verified' => 'true',
        'name' => 'Ada Okafor',
        'picture' => 'https://lh3.googleusercontent.com/a/photo',
    ], $overrides);
}

beforeEach(function () {
    config(['services.google.client_id' => 'test-client-id.apps.googleusercontent.com']);
});

it('registers a user and returns a token', function () {
    $res = $this->postJson('/api/auth/register', [
        'name' => 'Tunde Bello',
        'email' => 'Tunde@Example.com',
        'phone' => '0803 123 4567',
        'password' => 'secret123',
    ]);

    $res->assertCreated()
        ->assertJsonPath('user.email', 'tunde@example.com')
        ->assertJsonPath('user.phone', '+2348031234567')
        ->assertJsonPath('user.isVerified', false)
        ->assertJsonStructure(['user' => ['id', 'name', 'email'], 'token', 'expiresAt']);

    expect(User::where('email', 'tunde@example.com')->exists())->toBeTrue();
});

it('rejects a duplicate email and a bad phone number', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->postJson('/api/auth/register', [
        'name' => 'Someone',
        'email' => 'taken@example.com',
        'phone' => '12345',
        'password' => 'secret123',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone']);
});

it('signs in with the right password', function () {
    User::factory()->create(['email' => 'chidi@example.com', 'password' => 'secret123']);

    $this->postJson('/api/auth/login', ['email' => 'chidi@example.com', 'password' => 'secret123'])
        ->assertOk()
        ->assertJsonStructure(['user', 'token']);
});

it('gives the same message for a wrong password or unknown email', function () {
    User::factory()->create(['email' => 'chidi@example.com', 'password' => 'secret123']);

    $wrong = $this->postJson('/api/auth/login', ['email' => 'chidi@example.com', 'password' => 'nope12345']);
    $unknown = $this->postJson('/api/auth/login', ['email' => 'nobody@example.com', 'password' => 'nope12345']);

    $wrong->assertUnprocessable();
    $unknown->assertUnprocessable();
    expect($wrong->json('errors.email.0'))->toBe($unknown->json('errors.email.0'));
});

it('returns the signed-in user and signs out', function () {
    $token = $this->postJson('/api/auth/register', [
        'name' => 'Blessing A',
        'email' => 'blessing@example.com',
        'password' => 'secret123',
    ])->json('token');

    $this->getJson('/api/auth/me')->assertUnauthorized();

    $this->withToken($token)->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.email', 'blessing@example.com');

    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
});

it('creates an account from a verified Google sign-in', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(googleClaims())]);

    $this->postJson('/api/auth/google', ['credential' => 'fake.google.token'])
        ->assertCreated()
        ->assertJsonPath('user.email', 'ada@gmail.com')
        ->assertJsonPath('user.googleLinked', true)
        ->assertJsonPath('user.hasPassword', false)
        ->assertJsonPath('user.emailVerified', true);
});

it('links Google to an existing email account', function () {
    $existing = User::factory()->create(['email' => 'ada@gmail.com', 'password' => 'secret123']);
    Http::fake(['oauth2.googleapis.com/*' => Http::response(googleClaims())]);

    $this->postJson('/api/auth/google', ['credential' => 'fake.google.token'])
        ->assertOk()
        ->assertJsonPath('user.id', $existing->id)
        ->assertJsonPath('user.googleLinked', true);
});

it('rejects a Google token made for another app', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(googleClaims(['aud' => 'someone-else']))]);

    $this->postJson('/api/auth/google', ['credential' => 'fake.google.token'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential']);

    expect(User::count())->toBe(0);
});

it('tells Google-only users to use Google', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(googleClaims())]);
    $this->postJson('/api/auth/google', ['credential' => 'fake.google.token'])->assertCreated();

    $this->postJson('/api/auth/login', ['email' => 'ada@gmail.com', 'password' => 'anything1'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'This account uses Google. Tap "Continue with Google" to sign in.');
});
