<?php

use App\Models\Conversation;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    config(['rezlify.listings.disk' => 'public']);
    Storage::fake('public');

    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create();
});

function startChat(string $body = 'Hello, is this still available?'): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/conversations', ['listing_id' => test()->iphone->id, 'body' => $body]);
}

it('lets a buyer message a seller about an ad', function () {
    Sanctum::actingAs($this->buyer);

    startChat()
        ->assertCreated()
        ->assertJsonPath('data.role', 'buying')
        ->assertJsonPath('data.listing.id', $this->iphone->id)
        ->assertJsonPath('data.otherUser.name', 'Tunde Gadgets')
        ->assertJsonPath('data.lastMessage.preview', 'Hello, is this still available?')
        ->assertJsonPath('data.unread', false);

    // Messaging again about the same ad continues the same conversation.
    startChat('Can you do 650k?')->assertCreated();
    expect(Conversation::count())->toBe(1)
        ->and(Conversation::first()->messages()->count())->toBe(2);
});

it('shows the seller an unread conversation and clears it when opened', function () {
    Sanctum::actingAs($this->buyer);
    $id = startChat()->json('data.id');

    Sanctum::actingAs($this->seller);
    $this->getJson('/api/conversations/unread-count')->assertJsonPath('count', 1);
    $this->getJson('/api/conversations?filter=selling')
        ->assertOk()
        ->assertJsonPath('data.0.role', 'selling')
        ->assertJsonPath('data.0.unread', true)
        ->assertJsonPath('unreadTotal', 1);

    $this->getJson("/api/conversations/{$id}")
        ->assertOk()
        ->assertJsonCount(1, 'messages')
        ->assertJsonPath('messages.0.isMine', false);

    $this->getJson('/api/conversations/unread-count')->assertJsonPath('count', 0);
});

it('lets both sides reply, including photos, and fetch new messages', function () {
    Sanctum::actingAs($this->buyer);
    $id = startChat()->json('data.id');

    Sanctum::actingAs($this->seller);
    $first = $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Yes, it is.'])
        ->assertCreated()
        ->assertJsonPath('data.isMine', true)
        ->json('data.id');

    $this->post("/api/conversations/{$id}/messages", ['image' => UploadedFile::fake()->image('back.jpg', 900, 1200)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'image');

    Sanctum::actingAs($this->buyer);
    $this->getJson("/api/conversations/{$id}?after={$first}")
        ->assertOk()
        ->assertJsonCount(1, 'messages')
        ->assertJsonPath('messages.0.type', 'image');

    $this->getJson('/api/conversations')->assertJsonPath('data.0.lastMessage.preview', 'Photo');
});

it('flags messages that look like a scam', function () {
    Sanctum::actingAs($this->buyer);
    $id = startChat()->json('data.id');

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Send money to my account number 0123456789 first'])
        ->assertCreated()
        ->assertJsonPath('data.flagged', true);
});

it('keeps other people out of a conversation', function () {
    Sanctum::actingAs($this->buyer);
    $id = startChat()->json('data.id');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/conversations/{$id}")->assertNotFound();
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'hi'])->assertNotFound();
});

it("doesn't let sellers message themselves or chat about unavailable ads", function () {
    Sanctum::actingAs($this->seller);
    startChat()->assertUnprocessable();

    $this->iphone->markSold();
    Sanctum::actingAs($this->buyer);
    startChat()->assertNotFound();
});

it('stops messages after a block, both ways', function () {
    Sanctum::actingAs($this->buyer);
    $id = startChat()->json('data.id');

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/users/{$this->buyer->id}/block")->assertOk();
    $this->getJson('/api/conversations')->assertJsonPath('data.0.iBlockedThem', true);
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'hi'])->assertForbidden();

    Sanctum::actingAs($this->buyer);
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'hello?'])->assertForbidden();

    Sanctum::actingAs($this->seller);
    $this->deleteJson("/api/users/{$this->buyer->id}/block")->assertOk();
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Sorry, unblocked'])->assertCreated();
});

it('needs a message to send', function () {
    Sanctum::actingAs($this->buyer);
    startChat('')->assertUnprocessable()->assertJsonValidationErrors(['body']);
});

it('asks the AI about money talk the quick checks miss, and says why', function () {
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key']);
    \Illuminate\Support\Facades\Http::fake(['generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
        'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'check_message', 'args' => ['reason' => 'pay_first']]]]]]],
    ])]);
    \Illuminate\Support\Facades\Queue::fake();

    Sanctum::actingAs($this->buyer);
    $id = startChat()->json('data.id');

    Sanctum::actingAs($this->seller);
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Drop small money make I hold am for you'])->assertCreated();

    // Sending stays instant: the AI check is queued for the background.
    $message = \App\Models\Message::latest('id')->first();
    expect($message->flagged)->toBeFalse();
    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ScanMessageForScams::class, fn ($job) => $job->message->is($message));

    // The background worker runs it.
    (new \App\Jobs\ScanMessageForScams($message))->handle(app(\App\Services\Ai\AiClient::class));

    expect($message->fresh()->safety_code)->toBe('pay_first');

    Sanctum::actingAs($this->buyer);
    expect(collect($this->getJson("/api/conversations/{$id}")->json('messages'))->last()['safety'] ?? null)->toBe('pay_first');
});

it('tells the buyer in the chat whether they can pay with Buy now', function () {
    $expected = $this->iphone->fresh()->canBuyNow();

    // Loading everything up front keeps the chat list from querying per ad.
    \Illuminate\Database\Eloquent\Model::preventLazyLoading();
    Sanctum::actingAs($this->buyer);
    $id = startChat()->assertCreated()->json('data.id');

    $this->getJson("/api/conversations/{$id}")->assertOk()->assertJsonPath('conversation.listing.canBuyNow', $expected);
    $this->getJson('/api/conversations')->assertOk()->assertJsonPath('data.0.listing.canBuyNow', $expected);

    // The seller never gets a Buy now button for their own ad.
    Sanctum::actingAs($this->seller);
    $this->getJson("/api/conversations/{$id}")->assertOk()->assertJsonPath('conversation.listing.canBuyNow', false);
});
