<?php

use App\Models\User;
use App\Support\AiAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('sells extra AI tries once the free ones are used, and counts them down', function () {
    Sanctum::actingAs($user = User::factory()->create());
    config(['services.paystack.secret_key' => 'sk_test_x', 'eventai.groq_key' => 'test-key', 'rezlify.ai.site_builds_per_day' => 1]);
    // Today's one free build is already used.
    RateLimiter::hit($key = 'site-build:'.$user->id, 86_400);
    Http::preventStrayRequests();
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 20000, 'currency' => 'NGN', 'fees' => 300]]),
    ]);

    $this->postJson('/api/me/site/ai-build', ['description' => 'Radius builds websites for businesses in Akure.', 'designs' => ['orbit' => ['types' => ['hero']]]])
        ->assertStatus(429)->assertJsonPath('top_up.price', 200)->assertJsonPath('top_up.uses', 5);

    $reference = $this->postJson('/api/me/ai-top-ups', ['feature' => 'site_build'])
        ->assertCreated()->assertJsonPath('data.access_code', 'abc123')->json('data.reference');

    // Asking twice gives the tries once.
    $this->postJson("/api/me/ai-top-ups/{$reference}/check")->assertOk()->assertJsonPath('data.left', 5);
    $this->postJson("/api/me/ai-top-ups/{$reference}/check")->assertOk()->assertJsonPath('data.left', 5);

    expect(AiAllowance::count($user->id, 'site_build', $key, 1))->toBeTrue()
        ->and(AiAllowance::left($user->id, 'site_build'))->toBe(4)
        ->and(AiAllowance::left($user->id, 'video'))->toBe(0);
    AiAllowance::giveBack($user->id, 'site_build');
    expect(AiAllowance::left($user->id, 'site_build'))->toBe(5);

    $this->travel(25)->hours();
    expect(AiAllowance::left($user->id, 'site_build'))->toBe(0);
});
