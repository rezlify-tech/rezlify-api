<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function rvBook(): SermonBook
{
    return SermonBook::forceCreate([
        'user_id' => User::factory()->create()->id,
        'title' => 'Winning in 2027',
        'paid_at' => now(),
        'share_on' => true,
        'share_token' => 'rvtoken123',
    ]);
}

it('lets only someone who opened the book review it', function () {
    rvBook();
    $reader = ['X-Reader' => 'reader-aaaaaaaaaaaaaaaa'];
    $body = ['name' => 'Ada', 'rating' => 5, 'comment' => 'Helpful.'];

    $this->withHeaders($reader)->postJson('/api/public/books/rvtoken123/reviews', $body)->assertStatus(403);

    $this->withHeaders($reader)->getJson('/api/public/books/rvtoken123/content')->assertOk();
    $this->withHeaders($reader)->postJson('/api/public/books/rvtoken123/reviews', $body)
        ->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.average', 5);
});

it('keeps one review for each reader, and averages them', function () {
    rvBook();
    $a = ['X-Reader' => 'reader-aaaaaaaaaaaaaaaa'];
    $b = ['X-Reader' => 'reader-bbbbbbbbbbbbbbbb'];
    foreach ([$a, $b] as $h) {
        $this->withHeaders($h)->getJson('/api/public/books/rvtoken123/content')->assertOk();
    }

    $this->withHeaders($a)->postJson('/api/public/books/rvtoken123/reviews', ['name' => 'Ada', 'rating' => 3]);
    $this->withHeaders($a)->postJson('/api/public/books/rvtoken123/reviews', ['name' => 'Ada', 'rating' => 5, 'comment' => 'Changed my mind.']);
    $r = $this->withHeaders($b)->postJson('/api/public/books/rvtoken123/reviews', ['name' => 'Bola', 'rating' => 4])->assertOk();

    expect($r->json('data.count'))->toBe(2)->and($r->json('data.average'))->toBe(4.5);
    $this->getJson('/api/public/books/rvtoken123')->assertJsonPath('data.rating', 4.5)->assertJsonPath('data.rating_count', 2);
});

it('lets the author hide a review, and readers stop seeing it', function () {
    $book = rvBook();
    $reader = ['X-Reader' => 'reader-aaaaaaaaaaaaaaaa'];
    $this->withHeaders($reader)->getJson('/api/public/books/rvtoken123/content');
    $this->withHeaders($reader)->postJson('/api/public/books/rvtoken123/reviews', ['name' => 'Ada', 'rating' => 1, 'comment' => 'Rude words.']);

    $this->withHeaders($reader)->getJson('/api/public/books/rvtoken123/reviews')->assertJsonPath('data.count', 1);

    Sanctum::actingAs(User::find($book->user_id));
    $id = $this->getJson("/api/me/books/{$book->id}/reviews")->assertOk()->json('data.reviews.0.id');
    $this->putJson("/api/me/books/{$book->id}/reviews/{$id}", ['hidden' => true])->assertOk();

    $this->withHeaders($reader)->getJson('/api/public/books/rvtoken123/reviews')->assertJsonPath('data.count', 0);
});
