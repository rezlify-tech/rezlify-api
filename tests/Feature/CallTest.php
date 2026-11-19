<?php

use App\Events\CallAccepted;
use App\Events\CallEnded;
use App\Events\CallIncoming;
use App\Models\Call;
use App\Models\Listing;
use App\Models\User;
use App\Support\IceServers;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $iphone->user;
    $this->buyer = User::factory()->create();

    Sanctum::actingAs($this->buyer);
    $this->conversationId = $this->postJson('/api/conversations', ['listing_id' => $iphone->id, 'body' => 'Hi'])->json('data.id');
});

function ring(): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/conversations/'.test()->conversationId.'/calls');
}

it('rings the seller and gives connection details', function () {
    Event::fake([CallIncoming::class]);

    ring()->assertCreated()
        ->assertJsonPath('call.status', 'ringing')
        ->assertJsonPath('call.calleeId', $this->seller->id)
        ->assertJsonStructure(['iceServers' => [['urls']]]);

    Event::assertDispatched(CallIncoming::class, fn ($e) => $e->call->callee_id === $this->seller->id
        && $e->broadcastWith()['caller']['id'] === $this->buyer->id);
});

it("doesn't ring someone who is already on a call", function () {
    ring()->assertCreated();
    ring()->assertStatus(409);
});

it('connects when the seller picks up, and logs the call length in the chat', function () {
    // Stop the clock, so the 65 seconds below are exactly 65 however slow the test machine is.
    $this->freezeTime();
    $callId = ring()->json('call.id');

    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/calls/{$callId}/accept")->assertNotFound(); // only the person called can pick up

    Event::fake([CallAccepted::class, CallEnded::class]);
    Sanctum::actingAs($this->seller);
    $this->postJson("/api/calls/{$callId}/accept")->assertOk()->assertJsonPath('call.status', 'active');
    Event::assertDispatched(CallAccepted::class);

    $this->travel(65)->seconds();
    $this->postJson("/api/calls/{$callId}/end")
        ->assertOk()
        ->assertJsonPath('call.status', 'ended')
        ->assertJsonPath('call.durationSeconds', 65);
    Event::assertDispatched(CallEnded::class);

    // Hanging up twice is harmless.
    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/calls/{$callId}/end")->assertOk()->assertJsonPath('call.status', 'ended');

    $this->getJson("/api/conversations/{$this->conversationId}")
        ->assertJsonPath('messages.1.type', 'system')
        ->assertJsonPath('messages.1.body', 'Voice call · 01:05')
        ->assertJsonPath('messages.1.call.durationSeconds', 65);
});

it('counts an unanswered call as missed and shows it unread to the seller', function () {
    $callId = ring()->json('call.id');

    $this->postJson("/api/calls/{$callId}/end", ['reason' => 'no_answer'])->assertJsonPath('call.status', 'missed');

    Sanctum::actingAs($this->seller);
    $this->getJson('/api/conversations')
        ->assertJsonPath('data.0.lastMessage.preview', 'Missed voice call')
        ->assertJsonPath('data.0.unread', true);
});

it('lets the seller decline', function () {
    $callId = ring()->json('call.id');

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/calls/{$callId}/decline")->assertOk()->assertJsonPath('call.status', 'declined');

    // The line is free again.
    Sanctum::actingAs($this->buyer);
    ring()->assertCreated();
});

it('treats a call that rang too long as missed', function () {
    $callId = ring()->json('call.id');

    $this->travel(2)->minutes();
    Sanctum::actingAs($this->seller);
    $this->postJson("/api/calls/{$callId}/accept")->assertStatus(410);

    Sanctum::actingAs($this->buyer);
    ring()->assertCreated(); // the old one was cleared as missed
    expect(Call::find($callId)->status->value)->toBe('missed');
});

it('keeps other people out and respects blocks', function () {
    $callId = ring()->json('call.id');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/calls/{$callId}")->assertNotFound();
    $this->postJson("/api/calls/{$callId}/end")->assertNotFound();

    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/calls/{$callId}/end");

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/users/{$this->buyer->id}/block")->assertOk();

    Sanctum::actingAs($this->buyer);
    ring()->assertForbidden();
});

it('only lets the two people join the call channel', function () {
    $callId = ring()->json('call.id');
    $rule = Broadcast::getChannels()['call.{id}'];

    expect($rule($this->buyer, $callId))->toBeTrue()
        ->and($rule($this->seller, $callId))->toBeTrue()
        ->and($rule(User::factory()->create(), $callId))->toBeFalse();
});

it('makes short-lived TURN passwords when a secret is set', function () {
    config([
        'services.turn.urls' => 'turn:turn.example.com:3478',
        'services.turn.secret' => 'shh',
        'services.turn.ttl' => 600,
    ]);

    $servers = IceServers::for('user123');
    $turn = $servers[1];

    expect($turn['urls'])->toBe(['turn:turn.example.com:3478'])
        ->and($turn['username'])->toEndWith(':user123')
        ->and($turn['credential'])->toBe(base64_encode(hash_hmac('sha1', $turn['username'], 'shh', true)));
});
