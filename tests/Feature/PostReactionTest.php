<?php

use App\Enums\UserStatus;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    \App\Models\Setting::set('feed', 'on'); // the feed is off by default
    $this->ada = User::factory()->create(['name' => 'Ada Obi']);
    $this->segun = User::factory()->create(['name' => 'Segun Ade']);
    $this->tolu = User::factory()->create(['name' => 'Tolu Bello']);

    $this->post = new Post(['body' => 'Looking for a team of electricians to rewire a duplex in Alagbaka.', 'trade' => 'electrician']);
    $this->post->user_id = $this->ada->id;
    $this->post->save();
});

it('likes and unlikes a post, once per person', function () {
    Sanctum::actingAs($this->segun);

    $this->postJson("/api/posts/{$this->post->id}/like")->assertOk()->assertJsonPath('data.liked', true)->assertJsonPath('data.likesCount', 1);
    $this->postJson("/api/posts/{$this->post->id}/like")->assertJsonPath('data.likesCount', 1); // twice is still one

    Sanctum::actingAs($this->tolu);
    $this->postJson("/api/posts/{$this->post->id}/like")->assertJsonPath('data.likesCount', 2);
    $this->getJson("/api/posts/{$this->post->id}")->assertJsonPath('data.likesCount', 2)->assertJsonPath('data.likedByMe', true);
    $this->getJson('/api/feed')->assertJsonPath('data.0.likedByMe', true);

    $this->deleteJson("/api/posts/{$this->post->id}/like")->assertJsonPath('data.liked', false)->assertJsonPath('data.likesCount', 1);
    $this->deleteJson("/api/posts/{$this->post->id}/like")->assertJsonPath('data.likesCount', 1); // twice changes nothing
    $this->getJson('/api/feed')->assertJsonPath('data.0.likedByMe', false);

    app('auth')->forgetGuards();
    $this->getJson('/api/feed')->assertJsonPath('data.0.likesCount', 1)->assertJsonPath('data.0.likedByMe', false);
    $this->postJson("/api/posts/{$this->post->id}/like")->assertUnauthorized();
});

it('lets people comment publicly, oldest first, and keeps the count', function () {
    Sanctum::actingAs($this->segun);
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'I have a team of 4. Sent you a message.'])
        ->assertCreated()
        ->assertJsonPath('data.author.name', 'Segun Ade')
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.byPostAuthor', false)
        ->assertJsonPath('count', 1);

    Sanctum::actingAs($this->ada);
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Thanks Segun, replied.'])->assertCreated()->assertJsonPath('data.byPostAuthor', true);

    app('auth')->forgetGuards();
    $this->getJson("/api/posts/{$this->post->id}/comments")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.body', 'I have a team of 4. Sent you a message.')
        ->assertJsonPath('data.1.byPostAuthor', true)
        ->assertJsonPath('data.0.canDelete', false)
        ->assertJsonPath('count', 2);
    $this->getJson('/api/feed')->assertJsonPath('data.0.commentsCount', 2);
});

it('checks comments', function () {
    Sanctum::actingAs($this->segun);

    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => ''])->assertJsonValidationErrors('body');
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => str_repeat('a', 501)])->assertJsonValidationErrors('body');
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => "Pay into my brother's account first"])->assertJsonValidationErrors('body');

    config(['rezlify.posts.comments_per_day' => 1]);
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'First one'])->assertCreated();
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Second one'])->assertStatus(429);

    Sanctum::actingAs(User::factory()->create(['email_verified_at' => null]));
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Hello'])->assertForbidden();
});

it('lets the commenter or the post author delete a comment, and nobody else', function () {
    Sanctum::actingAs($this->segun);
    $a = $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Comment A'])->json('data.id');
    $b = $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Comment B'])->json('data.id');

    Sanctum::actingAs($this->tolu);
    $this->deleteJson("/api/comments/{$a}")->assertNotFound();

    Sanctum::actingAs($this->segun);
    $this->deleteJson("/api/comments/{$a}")->assertOk()->assertJsonPath('count', 1);

    Sanctum::actingAs($this->ada); // the post's author tidies their comments
    $this->getJson("/api/posts/{$this->post->id}/comments")->assertJsonPath('data.0.canDelete', true);
    $this->deleteJson("/api/comments/{$b}")->assertOk()->assertJsonPath('count', 0);

    expect($this->post->fresh()->comments_count)->toBe(0);
});

it('hides comments taken down or from suspended people, and stops comments on hidden posts', function () {
    Sanctum::actingAs($this->segun);
    $a = $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Comment A'])->json('data.id');
    Sanctum::actingAs($this->tolu);
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Comment B'])->assertCreated();

    PostComment::whereKey($a)->update(['hidden_at' => now()]);
    $this->tolu->forceFill(['status' => UserStatus::Suspended])->save();
    $this->getJson("/api/posts/{$this->post->id}/comments")->assertJsonCount(0, 'data');

    $this->post->forceFill(['hidden_at' => now()])->save();
    Sanctum::actingAs($this->segun);
    $this->postJson("/api/posts/{$this->post->id}/comments", ['body' => 'Still there?'])->assertNotFound();
    $this->postJson("/api/posts/{$this->post->id}/like")->assertNotFound();
});
