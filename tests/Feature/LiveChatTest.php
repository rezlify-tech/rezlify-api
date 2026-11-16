<?php

use App\Events\ConversationRead;
use App\Events\MessageSent;
use App\Models\Listing;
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
    $this->iphone = Listing::where('title', 'like', 'iPhone 13%')->first();
    $this->seller = $this->iphone->user;
    $this->buyer = User::factory()->create();
});

it('announces new messages to the chat and to both people', function () {
    Event::fake([MessageSent::class, ConversationRead::class]);
    Sanctum::actingAs($this->buyer);

    $id = $this->postJson('/api/conversations', ['listing_id' => $this->iphone->id, 'body' => 'Hi'])->json('data.id');

    Event::assertDispatched(MessageSent::class, function (MessageSent $e) use ($id) {
        $channels = collect($e->broadcastOn())->map->name->all();

        return $e->message->conversation_id === $id
            && in_array("private-conversation.{$id}", $channels, true)
            && in_array("private-user.{$this->buyer->id}", $channels, true)
            && in_array("private-user.{$this->seller->id}", $channels, true)
            && $e->broadcastWith()['message']['body'] === 'Hi';
    });
});

it('announces when the other person reads the chat', function () {
    Sanctum::actingAs($this->buyer);
    $id = $this->postJson('/api/conversations', ['listing_id' => $this->iphone->id, 'body' => 'Hi'])->json('data.id');

    Event::fake([MessageSent::class, ConversationRead::class]);
    Sanctum::actingAs($this->seller);

    $this->getJson("/api/conversations/{$id}")->assertOk();
    Event::assertDispatched(ConversationRead::class, fn (ConversationRead $e) => $e->userId === $this->seller->id && $e->lastReadId !== null);

    // Opening it again changes nothing, so nothing is announced again.
    Event::fake([ConversationRead::class]);
    $this->getJson("/api/conversations/{$id}")->assertOk();
    Event::assertNotDispatched(ConversationRead::class);
});

it('only lets the two people listen to a chat', function () {
    Sanctum::actingAs($this->buyer);
    $id = $this->postJson('/api/conversations', ['listing_id' => $this->iphone->id, 'body' => 'Hi'])->json('data.id');

    $channels = \Illuminate\Support\Facades\Broadcast::getChannels();
    $conversationRule = $channels['conversation.{id}'];
    $userRule = $channels['user.{id}'];

    expect($conversationRule($this->buyer, $id))->toBeTrue()
        ->and($conversationRule($this->seller, $id))->toBeTrue()
        ->and($conversationRule(User::factory()->create(), $id))->toBeFalse()
        ->and($userRule($this->buyer, $this->buyer->id))->toBeTrue()
        ->and($userRule($this->buyer, $this->seller->id))->toBeFalse();
});
