<?php

use App\Models\City;
use App\Models\Conversation;
use App\Models\Post;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    \App\Models\Setting::set('feed', 'on'); // the feed is off by default
    $this->seed(StateCitySeeder::class);
    $ondo = State::where('slug', 'ondo')->first();
    $akure = City::where('state_id', $ondo->id)->where('slug', 'akure')->first();

    $this->ada = User::factory()->create(['name' => 'Ada Obi', 'state_id' => $ondo->id, 'city_id' => $akure->id]);
    $this->segun = User::factory()->create(['name' => 'Segun Ade']);

    $this->post = new Post(['body' => 'Looking for a team of electricians to rewire a 4-bedroom duplex in Alagbaka.', 'trade' => 'electrician']);
    $this->post->user_id = $this->ada->id;
    $this->post->state_id = $ondo->id;
    $this->post->city_id = $akure->id;
    $this->post->save();
});

it('starts a private chat with whoever posted', function () {
    Sanctum::actingAs($this->segun);

    $res = $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => "Good afternoon. I'm an electrician in Akure with a team of 4. When can I come and see the house?"])
        ->assertCreated()
        ->assertJsonPath('data.about', 'post')
        ->assertJsonPath('data.listing', null)
        ->assertJsonPath('data.post.id', $this->post->id)
        ->assertJsonPath('data.post.isMine', false)
        ->assertJsonPath('data.otherUser.name', 'Ada Obi');

    $conversation = Conversation::find($res->json('data.id'));
    expect($conversation->post_id)->toBe($this->post->id)
        ->and($conversation->listing_id)->toBeNull()
        ->and($conversation->seller_id)->toBe($this->ada->id);

    // Ada sees it in her messages, marked as her own post, and can answer.
    Sanctum::actingAs($this->ada);
    $this->getJson('/api/conversations')->assertJsonPath('data.0.id', $conversation->id)->assertJsonPath('data.0.post.isMine', true);
    $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Tomorrow by 10am works.'])->assertCreated();
});

it('keeps one chat per person per post', function () {
    Sanctum::actingAs($this->segun);

    $first = $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => 'Hello, I can help.'])->json('data.id');
    $second = $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => 'Also, I have my own tools.'])->json('data.id');

    expect($second)->toBe($first)
        ->and(Conversation::where('post_id', $this->post->id)->count())->toBe(1)
        ->and(Conversation::find($first)->messages()->count())->toBe(2);
});

it('does not let people message their own post or a hidden one', function () {
    Sanctum::actingAs($this->ada);
    $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => 'Me again'])->assertStatus(422);

    $this->post->forceFill(['hidden_at' => now()])->save();
    Sanctum::actingAs($this->segun);
    $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => 'Hello'])->assertNotFound();
    $this->postJson('/api/conversations', ['post_id' => '01JXXXXXXXXXXXXXXXXXXXXXXX', 'body' => 'Hello'])->assertNotFound();
});

it('respects blocks', function () {
    Sanctum::actingAs($this->ada);
    $this->postJson("/api/users/{$this->segun->id}/block")->assertSuccessful();

    Sanctum::actingAs($this->segun);

    $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => 'Hello'])->assertForbidden();
});

it('needs an ad or a post', function () {
    Sanctum::actingAs($this->segun);

    $this->postJson('/api/conversations', ['body' => 'Hello'])->assertJsonValidationErrors(['listing_id', 'post_id']);
});

it('keeps the chat when the post is deleted', function () {
    Sanctum::actingAs($this->segun);
    $id = $this->postJson('/api/conversations', ['post_id' => $this->post->id, 'body' => 'Hello, I can help.'])->json('data.id');

    $this->post->delete();

    $this->getJson("/api/conversations/{$id}")->assertOk()->assertJsonPath('conversation.post', null);
    $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Are you still looking?'])->assertCreated();
});
