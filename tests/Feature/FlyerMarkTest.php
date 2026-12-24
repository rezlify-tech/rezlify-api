<?php

use App\Models\FlyerMarkPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('lets the organiser pay once to take the Rezlify mark off the attending picture', function () {
    Sanctum::actingAs(User::factory()->create());
    config(['services.paystack.secret_key' => 'sk_test_x']);
    Http::preventStrayRequests();
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 50000, 'currency' => 'NGN', 'fees' => 750]]),
    ]);

    $event = $this->postJson('/api/me/events', ['kind' => 'flyer', 'title' => 'Youth Summit', 'status' => 'open'])
        ->assertCreated()->assertJsonPath('data.flyer.clean', false)->assertJsonPath('data.flyer_mark_price', 500)->json('data');

    $this->postJson("/api/me/events/{$event['id']}/remove-mark")
        ->assertCreated()->assertJsonPath('data.access_code', 'abc123')->assertJsonPath('data.price', 500);
    $this->postJson("/api/me/events/{$event['id']}/remove-mark/check")->assertOk()->assertJsonPath('data.clean', true);

    $this->getJson("/api/events/{$event['slug']}")->assertOk()->assertJsonPath('data.flyer.clean', true);

    // Paid already: nothing more is charged.
    $this->postJson("/api/me/events/{$event['id']}/remove-mark")->assertOk()->assertJsonPath('data.clean', true);
    expect(FlyerMarkPayment::where('status', 'paid')->count())->toBe(1);
    Http::assertSentCount(2);

    // A copy of the event is a new event.
    $this->postJson("/api/me/events/{$event['id']}/duplicate")->assertCreated()->assertJsonPath('data.flyer.clean', false);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/me/events/{$event['id']}/remove-mark")->assertNotFound();
});
