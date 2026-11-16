<?php

use App\Events\MessageDeleted;
use App\Models\Listing;
use App\Models\Message;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $iphone->user;
    $this->buyer = User::factory()->create();

    Sanctum::actingAs($this->buyer);
    $this->conversationId = $this->postJson('/api/conversations', ['listing_id' => $iphone->id, 'body' => 'Is the battery original?'])->json('data.id');
    $this->firstId = Message::where('conversation_id', $this->conversationId)->value('id');
});

it('replies to a message with a quote', function () {
    Sanctum::actingAs($this->seller);

    $this->postJson("/api/conversations/{$this->conversationId}/messages", ['body' => 'Yes, never changed.', 'reply_to' => $this->firstId])
        ->assertCreated()
        ->assertJsonPath('data.replyTo.id', $this->firstId)
        ->assertJsonPath('data.replyTo.senderId', $this->buyer->id)
        ->assertJsonPath('data.replyTo.preview', 'Is the battery original?');

    $this->getJson("/api/conversations/{$this->conversationId}")
        ->assertJsonPath('messages.1.replyTo.preview', 'Is the battery original?');
});

it("won't quote a message from another chat", function () {
    $listing = Listing::where('title', 'like', 'HP EliteBook%')->first();
    Sanctum::actingAs($this->buyer);
    $otherChat = $this->postJson('/api/conversations', ['listing_id' => $listing->id, 'body' => 'Hello'])->json('data.id');
    $foreignId = Message::where('conversation_id', $otherChat)->value('id');

    $this->postJson("/api/conversations/{$this->conversationId}/messages", ['body' => 'hi', 'reply_to' => $foreignId])
        ->assertUnprocessable();
});

it('deletes your own message for everyone, keeping it for reports', function () {
    Event::fake([MessageDeleted::class]);

    $this->deleteJson("/api/conversations/{$this->conversationId}/messages/{$this->firstId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true)
        ->assertJsonPath('data.body', null);

    Event::assertDispatched(MessageDeleted::class);

    // Hidden from the other person too…
    Sanctum::actingAs($this->seller);
    $this->getJson("/api/conversations/{$this->conversationId}")
        ->assertJsonPath('messages.0.deleted', true)
        ->assertJsonPath('messages.0.body', null);
    $this->getJson('/api/conversations')->assertJsonPath('data.0.lastMessage.preview', 'Deleted message');

    // …but still in the database for moderators.
    expect(Message::find($this->firstId)->body)->toBe('Is the battery original?');
});

it("doesn't let you delete someone else's message or an old one", function () {
    Sanctum::actingAs($this->seller);
    $this->deleteJson("/api/conversations/{$this->conversationId}/messages/{$this->firstId}")->assertForbidden();

    Sanctum::actingAs($this->buyer);
    $this->getJson("/api/conversations/{$this->conversationId}")->assertJsonPath('messages.0.canDelete', true);

    $this->travel(61)->minutes();
    $this->getJson("/api/conversations/{$this->conversationId}")->assertJsonPath('messages.0.canDelete', false);
    $this->deleteJson("/api/conversations/{$this->conversationId}/messages/{$this->firstId}")->assertUnprocessable();
});

it('shows a quote of a deleted message as deleted', function () {
    Sanctum::actingAs($this->seller);
    $this->postJson("/api/conversations/{$this->conversationId}/messages", ['body' => 'Yes', 'reply_to' => $this->firstId]);

    Sanctum::actingAs($this->buyer);
    $this->deleteJson("/api/conversations/{$this->conversationId}/messages/{$this->firstId}")->assertOk();

    $this->getJson("/api/conversations/{$this->conversationId}")
        ->assertJsonPath('messages.1.replyTo.preview', 'Deleted message');
});
