<?php

use App\Models\RezaiProject;
use App\Models\Setting;
use App\Models\User;
use App\Services\Rezai\Projects;
use App\Support\AiAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k'], 'rezai.daily_limit' => 0, 'services.paystack.secret_key' => 'sk_test_x']);
    Bus::fake();
    Http::preventStrayRequests();
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/rez123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 50000, 'currency' => 'NGN', 'fees' => 750]]),
    ]);
});

it('sells no Rezlify AI builds until a price is set', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure'])
        ->assertStatus(422)->assertJsonMissingPath('top_up');
    $this->getJson('/api/me/rezai')->assertJsonPath('data.offer', null);
    $this->postJson('/api/me/rezai/top-ups')->assertStatus(503);
});

it('sells Rezlify AI builds once the free ones are used, and gives one back if the build fails', function () {
    Sanctum::actingAs($user = User::factory()->create());
    Setting::set('rezai_price_naira', '500');
    Setting::set('rezai_price_uses', '3');

    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure'])
        ->assertStatus(422)->assertJsonPath('top_up.price', 500)->assertJsonPath('top_up.uses', 3)->assertJsonPath('top_up.feature', 'rezai');

    $reference = $this->postJson('/api/me/rezai/top-ups')->assertCreated()->assertJsonPath('data.price', 500)->json('data.reference');
    $this->postJson("/api/me/rezai/top-ups/{$reference}/check")->assertOk()->assertJsonPath('data.left', 3);

    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure'])->assertStatus(202)->assertJsonPath('data.paid_left', 2);

    Projects::giveBack(RezaiProject::query()->sole());
    expect(AiAllowance::left($user->id, 'rezai'))->toBe(3)
        ->and(AiAllowance::left($user->id, 'site_build'))->toBe(0);
});
